<?php namespace App\Security\Markdown;

use Anomaly\MarkdownFieldType\MarkdownFieldTypePresenter;
use Anomaly\Streams\Platform\Support\Decorator;
use Anomaly\Streams\Platform\Support\Markdown;

/**
 * Class SecureMarkdownFieldTypePresenter
 *
 * Disables unconditional Twig evaluation of rendered Markdown content unless
 * explicitly enabled via field config (`parse_twig = true`), and enables
 * Parsedown SafeMode by default (`safe_mode = true`).
 */
class SecureMarkdownFieldTypePresenter extends MarkdownFieldTypePresenter
{
    /**
     * Return the rendered markdown content without executing Twig by default.
     *
     * @param  array $payload
     * @return string
     */
    public function render(array $payload = [])
    {
        $parsed = $this->parse();

        if (!$this->object->config('parse_twig', false)) {
            return (string) $parsed;
        }

        return (string) $this->template->render($parsed, (new Decorator())->decorate($payload));
    }

    /**
     * Return the parsed markdown HTML with SafeMode enabled by default.
     *
     * @return string
     */
    public function parse()
    {
        $markdown = new Markdown();

        if (method_exists($markdown, 'setSafeMode')) {
            $markdown->setSafeMode((bool) $this->object->config('safe_mode', true));
        }

        return $markdown->parse($this->object->getValue());
    }
}
