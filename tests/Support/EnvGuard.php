<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Support;

final class EnvGuard
{
    /** @var array<string, string|false> */
    private array $saved = [];

    /**
     * @param array<string, ?string> $values
     */
    public function set(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->saved)) {
                $this->saved[$key] = getenv($key);
            }

            if ($value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv(sprintf('%s=%s', $key, $value));
                $_ENV[$key] = $value;
            }
        }
    }

    public function restore(): void
    {
        foreach ($this->saved as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv(sprintf('%s=%s', $key, $value));
                $_ENV[$key] = $value;
            }
        }

        $this->saved = [];
    }
}
