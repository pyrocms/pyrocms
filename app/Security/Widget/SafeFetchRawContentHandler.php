<?php namespace App\Security\Widget;

use Anomaly\ConfigurationModule\Configuration\Contract\ConfigurationRepositoryInterface;
use Anomaly\DashboardModule\Widget\Contract\WidgetInterface;
use Anomaly\XmlFeedWidgetExtension\Command\FetchRawContent;
use Illuminate\Contracts\Container\Container;

/**
 * Class SafeFetchRawContentHandler
 *
 * Bus command handler mapped to `FetchRawContent` so XML feed stream fetches
 * enforce SSRF IP/scheme/redirect validation and strict TLS verification.
 */
class SafeFetchRawContentHandler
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
     * Handle the FetchRawContent command safely.
     *
     * @param  FetchRawContent $command
     * @return null|\SimplePie_Item[]
     */
    public function handle(FetchRawContent $command)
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

        $rss->set_raw_data($this->fetcher->fetchViaStream($url));
        $rss->init();

        return $rss->get_items(0, 5);
    }

    /**
     * Extract the protected widget property from the dispatched command.
     *
     * @param  FetchRawContent $command
     * @return WidgetInterface
     */
    protected function extractWidget(FetchRawContent $command): WidgetInterface
    {
        $reader = \Closure::bind(
            function () {
                return $this->widget;
            },
            $command,
            FetchRawContent::class
        );

        return $reader();
    }
}
