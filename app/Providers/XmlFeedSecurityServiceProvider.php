<?php namespace App\Providers;

use Anomaly\XmlFeedWidgetExtension\Command\FetchCurlContent;
use Anomaly\XmlFeedWidgetExtension\Command\FetchRawContent;
use App\Security\Widget\SafeFetchCurlContentHandler;
use App\Security\Widget\SafeFetchRawContentHandler;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\ServiceProvider;

/**
 * Class XmlFeedSecurityServiceProvider
 *
 * Maps XML Feed Widget fetch commands to SSRF- and TLS-hardened bus handlers.
 */
class XmlFeedSecurityServiceProvider extends ServiceProvider
{
    /**
     * Register command-to-handler mappings when the XML Feed extension is present.
     *
     * @param Dispatcher $dispatcher
     */
    public function boot(Dispatcher $dispatcher): void
    {
        $map = [];

        if (class_exists(FetchRawContent::class)) {
            $map[FetchRawContent::class] = SafeFetchRawContentHandler::class;
        }

        if (class_exists(FetchCurlContent::class)) {
            $map[FetchCurlContent::class] = SafeFetchCurlContentHandler::class;
        }

        if (!empty($map) && method_exists($dispatcher, 'map')) {
            $dispatcher->map($map);
        }
    }
}
