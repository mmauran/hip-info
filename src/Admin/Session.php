<?php
declare(strict_types=1);

namespace Hip\Admin;

/** Per-request view of a server-side session. Persisted by SessionMiddleware. */
final class Session
{
    public bool $destroyed = false;
    public bool $regenerate = false;
    public bool $dirty = false;

    public function __construct(public ?string $id, private array $data = []) {}

    public function get(string $k, mixed $default = null): mixed { return $this->data[$k] ?? $default; }
    public function set(string $k, mixed $v): void { $this->data[$k] = $v; $this->dirty = true; }
    public function all(): array { return $this->data; }

    public function csrf(): string
    {
        if (!isset($this->data['_csrf'])) {
            $this->set('_csrf', bin2hex(random_bytes(32)));
        }

        return $this->data['_csrf'];
    }

    public function flash(string $type, string $message): void
    {
        $this->data['_flash'][] = ['type' => $type, 'message' => $message];
        $this->dirty = true;
    }

    /** @return list<array{type:string,message:string}> */
    public function pullFlash(): array
    {
        $f = $this->data['_flash'] ?? [];
        if ($f) {
            unset($this->data['_flash']);
            $this->dirty = true;
        }

        return $f;
    }

    /** New id (and new CSRF token) after login/logout to prevent session fixation. */
    public function regenerate(): void
    {
        $this->regenerate = true;
        unset($this->data['_csrf']);
        $this->dirty = true;
    }

    public function destroy(): void { $this->destroyed = true; $this->data = []; }
}
