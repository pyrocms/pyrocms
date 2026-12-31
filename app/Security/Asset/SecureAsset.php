<?php namespace App\Security\Asset;

use Anomaly\Streams\Platform\Asset\Asset;

/**
 * Class SecureAsset
 *
 * Prevents arbitrary local filesystem reads through `Asset::add()` and
 * `Asset::content()` by validating paths against registered asset roots.
 */
class SecureAsset extends Asset
{
    /**
     * Add an asset to a collection after validating directory containment.
     *
     * @param  string $collection
     * @param  string $file
     * @param  array  $filters
     * @param  bool   $internal
     * @return $this
     * @throws \Exception
     */
    public function add($collection, $file, array $filters = [], $internal = false)
    {
        $resolved = $this->paths->realPath($file);

        if ($this->paths instanceof SecureAssetPaths && !$this->paths->isAllowedPath($resolved)) {
            throw new \InvalidArgumentException("Asset [{$resolved}] is outside allowed asset directories.");
        }

        return parent::add($collection, $file, $filters, $internal);
    }

    /**
     * Return the concatenated content of a collection, re-checking every file.
     *
     * @param  string $collection
     * @return string
     */
    public function content($collection)
    {
        if (!isset($this->collections[$collection])) {
            return '';
        }

        return join(
            "\n\n",
            array_flatten(
                array_map(
                    function ($asset) {
                        $files = glob($asset) ?: [];

                        return array_map(
                            function ($file) {
                                if ($this->paths instanceof SecureAssetPaths && !$this->paths->isAllowedPath($file)) {
                                    throw new \InvalidArgumentException(
                                        "Asset [{$file}] is outside allowed asset directories."
                                    );
                                }

                                return file_get_contents($file);
                            },
                            $files
                        );
                    },
                    array_keys($this->collections[$collection])
                )
            )
        );
    }
}
