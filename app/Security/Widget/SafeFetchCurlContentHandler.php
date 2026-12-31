<?php namespace App\Security\Widget;

use Anomaly\ConfigurationModule\Configuration\Contract\ConfigurationRepositoryInterface;
use Anomaly\DashboardModule\Widget\Contract\WidgetInterface;
use Anomaly\XmlFeedWidgetExtension\Command\FetchCurlContent;
use Illuminate\Contracts\Container\Container;

/**
 * Class SafeFetchCurlContentHandler
 *
 * Bus command handler mapped to `FetchCurlContent` so the cURL fallback also
 * enforces SSRF IP/scheme/redirect validation, DNS pinning, and strict TLS
 * verification instead of handing unvalidated URLs to SimplePie.
 */
class SafeFetchCurlContentHandler
{
    /**
     * @var Container
     */
    protected $container;

    /**
     * @var SafeFeedFetcher
     */
    protected $fetcher;

    /**
     * @param Container            $container
     * @param SafeFeedFetcher|null $fetcher
     */
    public function __construct(Container $container, ?SafeFeedFetcher $fetcher = null)
    {
        $this->container = $container;
        $this->fetcher   = $fetcher ?: new SafeFeedFetcher();
    }

    /**
     * Handle the FetchCurlContent command safely.
     *
     * @param  FetchCurlContent $command
     * @return null|\SimplePie_Item[]
     */
    public function handle(FetchCurlContent $command)
    {
        $widget = $this->extractWidget($command);

        /* @var \SimplePie $rss */
        $rss = $this->container->make(\SimplePie::class);

        /* @var ConfigurationRepositoryInterface $configuration */
        $configuration = $this->container->make(ConfigurationRepositoryInterface::class);

        $rss->enable_cache(false);

        $url = (string) $configuration->value(
            'anomaly.extension.xml_feed_widget::url',
            $widget->getId(),
            'https://pyrocms.com/posts/rss.xml'
        );

        $rss->set_raw_data($this->fetcher->fetchViaCurl($url));
        $rss->init();

        return $rss->get_items(0, 5);
    }

    /**
     * Extract the protected widget property from the dispatched command.
     *
     * @param  FetchCurlContent $command
     * @return WidgetInterface
     */
    protected function extractWidget(FetchCurlContent $command): WidgetInterface
    {
        $reader = \Closure::bind(
            function () {
                return $this->widget;
            },
            $command,
            FetchCurlContent::class
        );

        return $reader();
    }
}
