<?php namespace App\Security\Twig;

use Anomaly\Streams\Platform\Asset\Asset;
use Anomaly\Streams\Platform\StreamsPlugin;
use Anomaly\Streams\Platform\Support\Markdown;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Class SecureStreamsPlugin
 *
 * Hardens Twig functions and filters exposed by `StreamsPlugin`:
 * - Restricts `asset_*` to a safe method allowlist (blocking `content`, `addPath`,
 *   `setDirectory`, `realPath`, `lastModifiedAt`, and closure arguments).
 * - Blocks sensitive configuration keys/namespaces and scrubs secrets from
 *   returned arrays in `config()` and `config_*()`.
 * - Blocks auth, CSRF, 2FA, flash, and installer keys in `session()` / `session_*()`.
 * - Enables Parsedown SafeMode in the `markdown` filter.
 */
class SecureStreamsPlugin extends StreamsPlugin
{
    /**
     * Allowed methods for the `asset_*` wildcard Twig function.
     *
     * @var array<int, string>
     */
    protected static $allowedAssetMethods = [
        'add',
        'inline',
        'inlines',
        'url',
        'urls',
        'path',
        'paths',
        'asset',
        'script',
        'scripts',
        'style',
        'styles',
    ];

    /**
     * Return whether a configuration key should be hidden from Twig templates.
     *
     * @param  mixed $key
     * @return bool
     */
    public static function isRestrictedConfigKey($key): bool
    {
        if (!is_string($key) || trim($key) === '') {
            return true;
        }

        $normalized = strtolower(trim($key));

        $restrictedPrefixes = [
            'app.key',
            'app.previous_keys',
            'database',
            'mail',
            'services',
            'broadcasting',
            'queue',
            'filesystems',
            'auth',
            'session',
            'hashing',
            'logging',
            'sanctum',
            'cache.stores',
            'ignition',
            'flare',
            'sentry',
            'telescope',
            'horizon',
        ];

        foreach ($restrictedPrefixes as $prefix) {
            if ($normalized === $prefix || strpos($normalized, $prefix . '.') === 0) {
                return true;
            }
        }

        $segments = preg_split('/[.:\/]+/', $normalized);

        foreach ($segments as $segment) {
            if (preg_match('/^(?:key|previous_keys|secret|password|passwd|token|credential|credentials|private|dsn|cookie|cipher|encryption|webhook)$|(?:^|_)(?:key|secret|password|passwd|token|private|credential|credentials|dsn)(?:$|_)/', $segment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recursively strip sensitive keys when a config array is returned to Twig.
     *
     * @param  mixed $value
     * @return mixed
     */
    public static function sanitizeConfigValue($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        $sanitized = [];

        foreach ($value as $k => $v) {
            if (is_string($k) && static::isRestrictedConfigKey($k)) {
                continue;
            }

            $sanitized[$k] = static::sanitizeConfigValue($v);
        }

        return $sanitized;
    }

    /**
     * Return whether a session key should be hidden from Twig templates.
     *
     * @param  mixed $key
     * @return bool
     */
    public static function isRestrictedSessionKey($key): bool
    {
        if (!is_string($key) || trim($key) === '') {
            return true;
        }

        $normalized = strtolower(trim($key));

        $restrictedPrefixes = [
            '_token',
            '_flash',
            '_previous',
            'login_',
            'password_hash_',
            'users.two_factor',
            'anomaly.module.installer::',
        ];

        foreach ($restrictedPrefixes as $prefix) {
            if ($normalized === $prefix || strpos($normalized, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get hardened plugin functions.
     *
     * @return array
     */
    public function getFunctions()
    {
        $replacements = [
            'asset_*'   => new TwigFunction(
                'asset_*',
                function ($name) {
                    $method = camel_case($name);

                    if (!in_array($method, static::$allowedAssetMethods, true)) {
                        throw new \Exception('Function [asset_' . $name . '] does not exist.');
                    }

                    $arguments = array_slice(func_get_args(), 1);

                    if (static::hasClosureArgument($arguments)) {
                        throw new \Exception('Function [asset_' . $name . '] does not accept a closure.');
                    }

                    return call_user_func_array([app(Asset::class), $method], $arguments);
                },
                ['is_safe' => ['html']]
            ),
            'config'    => new TwigFunction(
                'config',
                function ($key = null, $default = null) {
                    if (static::isRestrictedConfigKey($key)) {
                        return $default;
                    }

                    return static::sanitizeConfigValue(config()->get($key, $default));
                }
            ),
            'config_*'  => new TwigFunction(
                'config_*',
                function ($name) {
                    if (!in_array($name, ['get', 'has'], true)) {
                        throw new \Exception('Function [config_' . $name . '] does not exist.');
                    }

                    $arguments = array_slice(func_get_args(), 1);
                    $key       = $arguments[0] ?? null;

                    if (static::isRestrictedConfigKey($key)) {
                        return $name === 'has' ? false : ($arguments[1] ?? null);
                    }

                    $result = call_user_func_array([config(), $name], $arguments);

                    return $name === 'get' ? static::sanitizeConfigValue($result) : $result;
                }
            ),
            'session'   => new TwigFunction(
                'session',
                function ($key = null, $default = null) {
                    if (static::isRestrictedSessionKey($key)) {
                        return $default;
                    }

                    return session()->get($key, $default);
                }
            ),
            'session_*' => new TwigFunction(
                'session_*',
                function ($name) {
                    if (!in_array($name, ['get', 'pull', 'has'], true)) {
                        throw new \Exception('Function [session_' . $name . '] does not exist.');
                    }

                    $arguments = array_slice(func_get_args(), 1);
                    $key       = $arguments[0] ?? null;

                    if (static::isRestrictedSessionKey($key)) {
                        return $name === 'has' ? false : ($arguments[1] ?? null);
                    }

                    return call_user_func_array([session(), $name], $arguments);
                }
            ),
        ];

        $functions = [];

        foreach (parent::getFunctions() as $function) {
            $name        = $function->getName();
            $functions[] = $replacements[$name] ?? $function;
        }

        return $functions;
    }

    /**
     * Get hardened plugin filters.
     *
     * @return array
     */
    public function getFilters()
    {
        $safeMarkdown = new TwigFilter(
            'markdown',
            function ($content) {
                $markdown = new Markdown();

                if (method_exists($markdown, 'setSafeMode')) {
                    $markdown->setSafeMode(true);
                }

                return $markdown->parse($content);
            },
            ['is_safe' => ['html']]
        );

        $filters = [];

        foreach (parent::getFilters() as $filter) {
            $filters[] = $filter->getName() === 'markdown' ? $safeMarkdown : $filter;
        }

        return $filters;
    }
}
