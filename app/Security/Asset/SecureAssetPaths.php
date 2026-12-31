<?php namespace App\Security\Asset;

use Anomaly\Streams\Platform\Asset\AssetPaths;
use Illuminate\Support\Str;

/**
 * Class SecureAssetPaths
 *
 * Enforces directory containment on registered asset path hints and rejects
 * arbitrary local paths outside known asset directories.
 */
class SecureAssetPaths extends AssetPaths
{
    /**
     * Return the real path for a given asset path while blocking traversal.
     *
     * @param  string $path
     * @return string
     * @throws \Exception
     */
    public function realPath($path)
    {
        if (is_string($path) && strpos($path, "\0") !== false) {
            throw new \InvalidArgumentException('Asset path contains null bytes.');
        }

        $hintRoot = null;

        if (Str::contains($path, '::')) {
            list($namespace, $relativePath) = explode('::', $path, 2);

            if (!isset($this->paths[$namespace])) {
                throw new \Exception("Path hint [{$namespace}::{$relativePath}] does not exist!");
            }

            $hintRoot = rtrim($this->paths[$namespace], '/\\');
            $path     = $hintRoot . '/' . ltrim($relativePath, '/\\');
        }

        if (strpos($path, '?v=')) {
            $path = substr($path, 0, strpos($path, '?v='));
        }

        if ($hintRoot !== null && !$this->isRemoteUrl($hintRoot) && !$this->isPathWithinRoot($path, $hintRoot)) {
            throw new \InvalidArgumentException("Asset path [{$path}] escapes registered path hint.");
        }

        return $path;
    }

    /**
     * Determine whether a resolved path is allowed for asset loading.
     *
     * @param  string $path
     * @return bool
     */
    public function isAllowedPath($path): bool
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return false;
        }

        if ($this->isRemoteUrl($path)) {
            return true;
        }

        foreach ($this->paths as $root) {
            if (!is_string($root) || $root === '' || $this->isRemoteUrl($root)) {
                continue;
            }

            if ($this->isPathWithinRoot($path, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return whether a path is a remote HTTP(S) or protocol-relative URL.
     *
     * @param  string $path
     * @return bool
     */
    protected function isRemoteUrl($path): bool
    {
        return (bool) preg_match('#^(?:https?:)?//#i', (string) $path);
    }

    /**
     * Verify that a local file or glob path resides strictly inside a root directory.
     *
     * @param  string $path
     * @param  string $root
     * @return bool
     */
    protected function isPathWithinRoot(string $path, string $root): bool
    {
        $realRoot = realpath($root);

        if ($realRoot === false) {
            return false;
        }

        $target = $path;

        if (strpbrk($target, '*?[') !== false) {
            while ($target !== '' && strpbrk($target, '*?[') !== false) {
                $parent = dirname($target);

                if ($parent === $target) {
                    return false;
                }

                $target = $parent;
            }
        }

        $realTarget = realpath($target);

        if ($realTarget === false) {
            if (preg_match('#(^|[\\\\/])\.\.($|[\\\\/])#', $path)) {
                return false;
            }

            $ancestor = $target;

            while ($ancestor !== '' && $realTarget === false) {
                $parent = dirname($ancestor);

                if ($parent === $ancestor) {
                    return false;
                }

                $ancestor   = $parent;
                $realTarget = realpath($ancestor);
            }

            if ($realTarget === false) {
                return false;
            }
        }

        $normalizedRoot   = rtrim(str_replace('\\', '/', $realRoot), '/');
        $normalizedTarget = rtrim(str_replace('\\', '/', $realTarget), '/');

        if (DIRECTORY_SEPARATOR === '\\') {
            $normalizedRoot   = strtolower($normalizedRoot);
            $normalizedTarget = strtolower($normalizedTarget);
        }

        return $normalizedTarget === $normalizedRoot
            || strpos($normalizedTarget, $normalizedRoot . '/') === 0;
    }
}
