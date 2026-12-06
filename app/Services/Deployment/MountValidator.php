<?php

namespace App\Services\Deployment;

use RuntimeException;

class MountValidator
{
    /** @return array{target: string, filesystem: string, root: string} */
    public function validate(string $storage, string $coveredPath, ?string $mountInfo = null): array
    {
        $storage = rtrim(str_replace('\\', '/', $storage), '/');
        $coveredPath = str_replace('\\', '/', $coveredPath);
        if ($coveredPath !== $storage && ! str_starts_with($coveredPath, $storage.'/')) {
            throw new RuntimeException('Configured data path is outside persistent storage.');
        }
        $mountInfo ??= @file_get_contents('/proc/self/mountinfo') ?: '';
        $covering = null;
        foreach (explode("\n", $mountInfo) as $line) {
            $parts = explode(' - ', $line, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $left = explode(' ', $parts[0]);
            $right = explode(' ', $parts[1]);
            if (count($left) < 6 || count($right) < 3) {
                continue;
            }
            $decode = fn (string $value): string => preg_replace_callback('/\\\\([0-7]{3})/', fn (array $match): string => chr(octdec($match[1])), $value);
            $target = rtrim($decode($left[4]), '/') ?: '/';
            if ($coveredPath !== $target && ! str_starts_with($coveredPath, rtrim($target, '/').'/')) {
                continue;
            }
            if ($covering === null || strlen($target) >= strlen($covering['target'])) {
                $covering = ['target' => $target, 'filesystem' => $right[0], 'root' => $decode($left[3]),
                    'readonly' => in_array('ro', explode(',', $left[5]), true) || in_array('ro', explode(',', $right[2]), true)];
            }
        }
        if ($covering === null || $covering['target'] !== $storage || $covering['readonly']
            || in_array($covering['filesystem'], ['overlay', 'tmpfs', 'ramfs', 'rootfs'], true)) {
            throw new RuntimeException('Required writable persistent storage mount is missing, unexpected, or read-only.');
        }
        unset($covering['readonly']);

        return $covering;
    }
}
