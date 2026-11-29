<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ValidationException;
use App\Services\Validator;
use Tests\TestCase;

final class ValidatorTest extends TestCase
{
    public function testAcceptsCompliantPassword(): void
    {
        $this->assertSame('Correct-Horse-Battery-9', Validator::password('Correct-Horse-Battery-9'));
    }

    public function testRejectsShortAndLongPasswords(): void
    {
        $this->assertThrows(ValidationException::class, fn () => Validator::password('Short-Pass-1'), '14 to 128');
        $this->assertThrows(ValidationException::class, fn () => Validator::password('Aa1' . str_repeat('xy', 63)), '14 to 128');
    }

    public function testCountsCharactersNotBytes(): void
    {
        // 14 characters but 28 bytes: strlen() would wrongly accept a 7-character multibyte password.
        $this->assertSame('Ääääbbbbcccc1Z', Validator::password('Ääääbbbbcccc1Z'));
        $this->assertThrows(ValidationException::class, fn () => Validator::password('Ääää1Zé'), '14 to 128');
    }

    public function testRequiresCharacterClasses(): void
    {
        $this->assertThrows(ValidationException::class, fn () => Validator::password('alllowercase-123'), 'upper-case');
        $this->assertThrows(ValidationException::class, fn () => Validator::password('ALLUPPERCASE-123'), 'upper-case');
        $this->assertThrows(ValidationException::class, fn () => Validator::password('No-Digits-At-All'), 'number');
    }

    public function testRejectsRepeatedRunsAndPersonalValues(): void
    {
        $this->assertThrows(ValidationException::class, fn () => Validator::password('Aaaaaaa-Bbbbb-12'), 'repeated');
        $this->assertThrows(
            ValidationException::class,
            fn () => Validator::password('Jdoe-Secure-Pass-1', ['jdoe', 'jane@example.com']),
            'username',
        );
        $this->assertThrows(
            ValidationException::class,
            fn () => Validator::password('My-jane-Password-1', ['someone', 'jane@example.com']),
            'email',
        );
    }

    public function testRejectsNonStringPassword(): void
    {
        $this->assertThrows(ValidationException::class, fn () => Validator::password(['x']));
        $this->assertThrows(ValidationException::class, fn () => Validator::password(null));
    }

    public function testTextTrimsAndEnforcesRules(): void
    {
        $this->assertSame('Engineering', Validator::text('  Engineering  ', 'name'));
        $e = $this->assertThrows(ValidationException::class, fn () => Validator::text('   ', 'name'), 'name is required');
        $this->assertSame('name', $e->field);
        $this->assertSame(422, $e->status);
        $this->assertThrows(ValidationException::class, fn () => Validator::text(str_repeat('é', 11), 'name', 10), 'at most 10');
        $this->assertSame(str_repeat('é', 10), Validator::text(str_repeat('é', 10), 'name', 10));
        $this->assertThrows(ValidationException::class, fn () => Validator::text("bad\x00value", 'name'), 'control');
        $this->assertThrows(ValidationException::class, fn () => Validator::text(['array'], 'name'), 'must be a string');
        $this->assertSame("line one\nline two", Validator::text("line one\nline two", 'notes', 100));
        $this->assertNull(Validator::optionalText('  ', 'notes'));
    }

    public function testEmail(): void
    {
        $this->assertSame('jane@example.com', Validator::email(' Jane@Example.com '));
        $this->assertThrows(ValidationException::class, fn () => Validator::email('not-an-email'), 'valid email');
        $this->assertNull(Validator::email('', 'email', false));
    }

    public function testInt(): void
    {
        $this->assertSame(5, Validator::int(5, 'n', 1, 10));
        $this->assertSame(5, Validator::int('5', 'n', 1, 10));
        $this->assertNull(Validator::int(null, 'n', 1, 10, false));
        $this->assertThrows(ValidationException::class, fn () => Validator::int('5.5', 'n', 1, 10), 'integer');
        $this->assertThrows(ValidationException::class, fn () => Validator::int(true, 'n', 1, 10), 'integer');
        $this->assertThrows(ValidationException::class, fn () => Validator::int(11, 'n', 1, 10), 'between');
    }

    public function testEnumBoolUsernamePhone(): void
    {
        $this->assertSame('open', Validator::enum('open', 'status', ['open', 'closed']));
        $this->assertThrows(ValidationException::class, fn () => Validator::enum('OPEN', 'status', ['open']), 'one of');
        $this->assertTrue(Validator::bool(true, 'flag'));
        $this->assertThrows(ValidationException::class, fn () => Validator::bool('true', 'flag'));
        $this->assertSame('j.doe-1', Validator::username('J.Doe-1'));
        $this->assertThrows(ValidationException::class, fn () => Validator::username('a'));
        $this->assertThrows(ValidationException::class, fn () => Validator::username('jdoe; drop'));
        $this->assertSame('+1 (555) 010-2000', Validator::phone('+1 (555) 010-2000'));
        $this->assertThrows(ValidationException::class, fn () => Validator::phone('call me'));
    }

    public function testOnlyKeys(): void
    {
        Validator::onlyKeys(['a' => 1], ['a', 'b']);
        $e = $this->assertThrows(ValidationException::class, fn () => Validator::onlyKeys(['role' => 'admin'], ['name']), 'Unknown field: role');
        $this->assertSame('role', $e->field);
    }
}
