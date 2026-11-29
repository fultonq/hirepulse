<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\AuditLogger;
use App\Services\Validator;
use PDO;

/**
 * Shared list/show/create/update/delete behaviour. Every successful mutation is
 * written to the audit log inside the same transaction as the change.
 *
 * Table, column and SQL fragments returned by subclasses are compile-time
 * constants; user input only ever reaches SQL through bound parameters.
 */
abstract class CrudController
{
    /** Physical table used for INSERT/UPDATE/DELETE. */
    abstract protected function table(): string;

    /** Audit entity type, e.g. "department". */
    abstract protected function entity(): string;

    /** @return list<string> Columns accepted from clients on create/update. */
    abstract protected function fields(): array;

    /**
     * Validate client input. $existing is null on create (all required fields
     * enforced) and the current row on update (only supplied fields validated).
     *
     * @param array<string, mixed>      $input
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed> column => value
     */
    abstract protected function validate(array $input, ?array $existing, Request $request): array;

    /** FROM clause for reads (may join). */
    protected function from(): string
    {
        return $this->table();
    }

    /** Qualified id column for reads. */
    protected function idColumn(): string
    {
        return 'id';
    }

    protected function selectList(): string
    {
        return '*';
    }

    protected function orderBy(): string
    {
        return $this->idColumn() . ' DESC';
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} WHERE fragments and params from query filters. */
    protected function filters(Request $request): array
    {
        return [[], []];
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} Row-level authorisation applied to every read. */
    protected function scope(Request $request): array
    {
        return [[], []];
    }

    /** @return array<string, mixed> Server-controlled columns added on insert. */
    protected function insertDefaults(Request $request): array
    {
        return [];
    }

    /** @param array<string, mixed> $data */
    protected function afterCreate(PDO $db, int $id, array $data, Request $request): void
    {
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    protected function present(array $row): array
    {
        return $row;
    }

    public function index(Request $request): Response
    {
        $limit = $request->queryInt('limit', 50, 1, 200);
        $offset = $request->queryInt('offset', 0, 0, 10_000_000);
        [$where, $params] = $this->filters($request);
        [$scopeWhere, $scopeParams] = $this->scope($request);
        $where = [...$where, ...$scopeWhere];
        $params = [...$params, ...$scopeParams];
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $db = Database::connection();
        $count = $db->prepare('SELECT COUNT(*) FROM ' . $this->from() . $whereSql);
        $count->execute($params);

        $rows = $db->prepare(
            'SELECT ' . $this->selectList() . ' FROM ' . $this->from() . $whereSql
            . ' ORDER BY ' . $this->orderBy() . " LIMIT {$limit} OFFSET {$offset}"
        );
        $rows->execute($params);

        return JsonResponse::make([
            'data' => array_map(fn (array $row): array => $this->present($row), $rows->fetchAll()),
            'meta' => ['total' => (int) $count->fetchColumn(), 'limit' => $limit, 'offset' => $offset],
        ]);
    }

    /** @param array<string, int> $params */
    public function show(Request $request, array $params): Response
    {
        return JsonResponse::make(['data' => $this->present($this->find($request, $params['id']))]);
    }

    public function store(Request $request): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, $this->fields());
        $data = $this->validate($input, null, $request);

        $id = Database::transaction(function (PDO $db) use ($data, $request): int {
            $row = $data + $this->insertDefaults($request);
            $columns = array_keys($row);
            $db->prepare(
                'INSERT INTO ' . $this->table() . ' (' . implode(', ', $columns) . ') VALUES (:'
                . implode(', :', $columns) . ')'
            )->execute($row);
            $id = (int) $db->lastInsertId();
            $this->afterCreate($db, $id, $data, $request);
            AuditLogger::record(
                $this->entity() . '.create',
                $this->entity(),
                $id,
                ['fields' => array_keys(array_filter($data, static fn (mixed $v): bool => $v !== null))],
                $request,
            );
            return $id;
        });

        return JsonResponse::make(['data' => $this->present($this->find($request, $id))], 201);
    }

    /** @param array<string, int> $params */
    public function update(Request $request, array $params): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, $this->fields());
        if ($input === []) {
            throw new ValidationException('body', 'No fields to update');
        }

        Database::transaction(function (PDO $db) use ($request, $params, $input): void {
            $existing = $this->find($request, $params['id'], true);
            $data = $this->validate($input, $existing, $request);
            $changed = array_filter(
                $data,
                static fn (mixed $value, string $column): bool => ($existing[$column] ?? null) !== $value,
                ARRAY_FILTER_USE_BOTH,
            );
            if ($changed === []) {
                return;
            }
            $assignments = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($changed)));
            $db->prepare('UPDATE ' . $this->table() . " SET {$assignments} WHERE id = :id")
                ->execute($changed + ['id' => $params['id']]);
            AuditLogger::record(
                $this->entity() . '.update',
                $this->entity(),
                $params['id'],
                ['fields' => array_keys($changed)],
                $request,
            );
        });

        return $this->show($request, $params);
    }

    /** @param array<string, int> $params */
    public function destroy(Request $request, array $params): Response
    {
        Database::transaction(function (PDO $db) use ($request, $params): void {
            $this->find($request, $params['id'], true);
            $db->prepare('DELETE FROM ' . $this->table() . ' WHERE id = :id')->execute(['id' => $params['id']]);
            AuditLogger::record($this->entity() . '.delete', $this->entity(), $params['id'], [], $request);
        });
        return JsonResponse::noContent();
    }

    /** @return array<string, mixed> */
    protected function find(Request $request, int $id, bool $forUpdate = false): array
    {
        [$scopeWhere, $scopeParams] = $this->scope($request);
        $where = implode(' AND ', [$this->idColumn() . ' = :__id', ...$scopeWhere]);
        $stmt = Database::connection()->prepare(
            'SELECT ' . $this->selectList() . ' FROM ' . $this->from() . " WHERE {$where}"
            . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['__id' => $id] + $scopeParams);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, ucfirst(str_replace('_', ' ', $this->entity())) . ' not found', 'not_found');
        }
        return $row;
    }

    /** Escape LIKE wildcards in a user-supplied search term. */
    protected static function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }

    /** True when a field should be validated: always on create, only if present on update. */
    protected static function wants(array $input, string $key, ?array $existing): bool
    {
        return $existing === null || array_key_exists($key, $input);
    }
}
