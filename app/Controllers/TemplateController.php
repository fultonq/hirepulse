<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Services\Validator;

/** Reusable candidate communication templates (outreach, interview, offer, rejection). */
final class TemplateController extends CrudController
{
    public const CATEGORIES = ['outreach', 'interview', 'offer', 'rejection', 'other'];

    protected function table(): string
    {
        return 'templates';
    }

    protected function entity(): string
    {
        return 'template';
    }

    protected function fields(): array
    {
        return ['name', 'category', 'subject', 'body'];
    }

    protected function selectList(): string
    {
        return 'id, name, category, subject, body, created_by, created_at, updated_at';
    }

    protected function orderBy(): string
    {
        return 'name ASC';
    }

    protected function filters(Request $request): array
    {
        $where = [];
        $params = [];
        $category = $request->queryString('category', 20);
        if ($category !== null) {
            $where[] = 'category = :category';
            $params['category'] = Validator::enum($category, 'category', self::CATEGORIES);
        }
        $q = $request->queryString('q');
        if ($q !== null) {
            $where[] = 'name LIKE :q';
            $params['q'] = self::like($q);
        }
        return [$where, $params];
    }

    protected function insertDefaults(Request $request): array
    {
        return ['created_by' => $request->userId()];
    }

    protected function validate(array $input, ?array $existing, Request $request): array
    {
        $data = [];
        if (self::wants($input, 'name', $existing)) {
            $data['name'] = Validator::text($input['name'] ?? null, 'name', 120);
        }
        if (self::wants($input, 'category', $existing)) {
            $data['category'] = Validator::enum($input['category'] ?? ($existing === null ? 'other' : null), 'category', self::CATEGORIES);
        }
        if (self::wants($input, 'subject', $existing)) {
            $data['subject'] = Validator::optionalText($input['subject'] ?? null, 'subject', 255);
        }
        if (self::wants($input, 'body', $existing)) {
            $data['body'] = Validator::text($input['body'] ?? null, 'body', 20000);
        }
        return $data;
    }
}
