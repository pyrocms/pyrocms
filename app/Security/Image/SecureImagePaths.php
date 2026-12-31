<?php namespace App\Security\Image;

use Anomaly\Streams\Platform\Image\ImagePaths;
use Illuminate\Support\Str;

/**
 * Class SecureImagePaths
 *
 * Enforces directory containment for image path hints and local image paths.
 */
class SecureImagePaths extends ImagePaths
{
    /**
     * Return the real path for a given image path while blocking traversal.
     *
     * @param  string $path
     * @return string
     * @throws \Exception
     */
    public function realPath($path)
    {
        if (is_string($path) && strpos($path, "\0") !== false) {
            throw new \InvalidArgumentException('Image path contains null bytes.');
        }

        if (Str::contains($path, '::')) {
            list($namespace, $relativePath) = explode('::', $path, 2);

            if (!isset($this->paths[$namespace])) {
                throw new \Exception("Path hint [{$namespace}::{$relativePath}] does not exist!");
            }

            $hintRoot = rtrim($this->paths[$namespace], '/\\');
            $resolved = $hintRoot . '/' . ltrim($relativePath, '/\\');

            if (!$this->isRemoteUrl($hintRoot) && !$this->isPathWithinRoot($resolved, $hintRoot)) {
                throw new \InvalidArgumentException("Image path [{$resolved}] escapes registered path hint.");
            }

            return $resolved;
        }

        return $path;
    }

    /**
     * Determine whether a local image path resides inside an allowed root directory.
     *
     * @param  string $path
     * @return bool
     */
    public function isAllowedPath($path): bool
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return false;
        }

        $roots = array_values($this->paths);

        if (function_exists('public_path')) {
            $roots[] = public_path();
        }

        foreach ($roots as $root) {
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
     * Verify that a local path resides strictly inside a root directory.
     *
     * @param  string $path
     * @param  string $root
     * @return bool
     */
    protected function isPathWithinRoot(string $path, string $root): bool
    {
        $realRoot   = realpath($root);
        $realTarget = realpath($path);

        if ($realRoot === false || $realTarget === false) {
            return false;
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
