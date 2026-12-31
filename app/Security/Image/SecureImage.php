<?php namespace App\Security\Image;

use Anomaly\FilesModule\File\Contract\FileInterface;
use Anomaly\Streams\Platform\Addon\FieldType\FieldType;
use Anomaly\Streams\Platform\Image\Image;
use Illuminate\Support\Str;
use League\Flysystem\File;
use Robbo\Presenter\Presenter;

/**
 * Class SecureImage
 *
 * Hardens `Image`:
 * - Fixes `__call()` visibility bypass so Twig cannot invoke protected methods
 *   such as `dumpImage()`.
 * - Restricts local string image paths to registered image roots.
 * - Guards remote image reads in `dumpImage()` against SSRF (private/loopback/
 *   reserved IPv4 & IPv6) with TLS verification and redirects disabled.
 */
class SecureImage extends Image
{
    /**
     * Set the image source after enforcing local root containment.
     *
     * @param  mixed $image
     * @return $this
     */
    public function setImage($image)
    {
        $candidate = $image;

        if ($candidate instanceof Presenter) {
            $candidate = $candidate->getObject();
        }

        if ($candidate instanceof FieldType) {
            $candidate = $candidate->getValue();
        }

        if (is_string($candidate) && $candidate !== '') {
            if (Str::contains($candidate, '::')) {
                $candidate = $this->paths->realPath($candidate);
            }

            if (
                !preg_match('#^(?:https?:)?//#i', $candidate)
                && !str_is('*://*', $candidate)
                && $this->paths instanceof SecureImagePaths
                && !$this->paths->isAllowedPath($candidate)
            ) {
                throw new \InvalidArgumentException("Image [{$candidate}] is outside allowed image directories.");
            }
        }

        return parent::setImage($image);
    }

    /**
     * Make an Intervention Image instance with path containment checks.
     *
     * @return \Intervention\Image\Image|null
     */
    protected function makeImage()
    {
        if (
            is_string($this->image)
            && !str_is('*://*', $this->image)
            && file_exists($this->image)
            && $this->paths instanceof SecureImagePaths
            && !$this->paths->isAllowedPath($this->image)
        ) {
            throw new \InvalidArgumentException("Image [{$this->image}] is outside allowed image directories.");
        }

        return parent::makeImage();
    }

    /**
     * Dump image bytes safely with local containment and SSRF/TLS guards.
     *
     * @return string|null
     */
    protected function dumpImage()
    {
        if ($this->image instanceof FileInterface) {
            return app('filesystem')->disk($this->image->getDiskSlug())->read($this->image->path());
        }

        if (is_string($this->image) && str_is('*://*', $this->image)) {
            list($disk, $path) = explode('://', $this->image, 2);

            if (!preg_match('#^(?:https?:)?//#i', $this->image)) {
                return app('filesystem')->disk($disk)->read($path);
            }
        }

        if (is_string($this->image) && preg_match('#^(?:https?:)?//#i', $this->image)) {
            $url   = strpos($this->image, '//') === 0 ? 'https:' . $this->image : $this->image;
            $parts = parse_url($url);
            $host  = isset($parts['host']) ? trim($parts['host'], '[]') : '';

            if ($host === '') {
                throw new \InvalidArgumentException('Invalid remote image URL.');
            }

            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $ips = [$host];
            } else {
                $ips  = @gethostbynamel($host) ?: [];
                $aaaa = function_exists('dns_get_record') ? (@dns_get_record($host, DNS_AAAA) ?: []) : [];

                foreach ($aaaa as $record) {
                    if (!empty($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }

            if (empty($ips)) {
                throw new \InvalidArgumentException('Unable to resolve remote image host.');
            }

            foreach ($ips as $ip) {
                $checkIp = $ip;

                if (stripos($checkIp, '::ffff:') === 0) {
                    $mapped = substr($checkIp, 7);

                    if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                        $checkIp = $mapped;
                    }
                }

                if (!filter_var($checkIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    throw new \InvalidArgumentException("Remote image host [{$host}] resolves to a restricted IP.");
                }
            }

            $context = stream_context_create([
                'http' => [
                    'follow_location' => 0,
                    'timeout'         => 10,
                ],
                'ssl'  => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true,
                ],
            ]);

            return file_get_contents($url, false, $context);
        }

        if (is_string($this->image) && file_exists($this->image)) {
            if ($this->paths instanceof SecureImagePaths && !$this->paths->isAllowedPath($this->image)) {
                throw new \InvalidArgumentException("Image [{$this->image}] is outside allowed image directories.");
            }

            return file_get_contents($this->image);
        }

        if ($this->image instanceof File) {
            return $this->image->read();
        }

        if ($this->image instanceof Image) {
            return $this->image->encode();
        }

        return null;
    }

    /**
     * Handle dynamic method calls without exposing protected/private methods.
     *
     * @param  string $name
     * @param  array  $arguments
     * @return $this|mixed
     */
    public function __call($name, $arguments)
    {
        if (in_array($name, $this->getAllowedMethods(), true)) {
            return $this->addAlteration($name, $arguments);
        }

        if ($this->macros->isMacro($macro = snake_case($name))) {
            return $this->macro($macro);
        }

        if (!method_exists($this, $name)) {
            array_set($this->attributes, $name, array_shift($arguments));

            return $this;
        }

        throw new \BadMethodCallException('Method [' . $name . '] is not publicly accessible.');
    }
}
