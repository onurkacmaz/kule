<?php

namespace Features\Mcp\Operations;

final class ProjectOperationOutput
{
    public function __invoke(array $value, array $paths): array
    {
        $projected = [];

        foreach ($paths as $path) {
            [$exists, $branch] = $this->branch($value, explode('.', $path));
            if ($exists && is_array($branch)) {
                $projected = array_replace_recursive($projected, $branch);
            }
        }

        return $projected;
    }

    private function branch(mixed $value, array $segments): array
    {
        if ($segments === []) {
            return [is_scalar($value) || $value === null, $value];
        }

        if (! is_array($value)) {
            return [false, null];
        }

        $key = array_shift($segments);

        if ($key === '*') {
            if (! array_is_list($value)) {
                return [false, null];
            }

            $rows = [];
            foreach ($value as $index => $row) {
                [$exists, $branch] = $this->branch($row, $segments);
                $rows[$index] = $exists ? $branch : [];
            }

            return [true, $rows];
        }

        if (! array_key_exists($key, $value)) {
            return [false, null];
        }

        [$exists, $branch] = $this->branch($value[$key], $segments);

        return [$exists, [$key => $branch]];
    }
}
