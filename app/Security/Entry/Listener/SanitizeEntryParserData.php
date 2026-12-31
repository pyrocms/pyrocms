<?php namespace App\Security\Entry\Listener;

use Anomaly\Streams\Platform\Entry\Event\GatherParserData;
use App\Security\Entry\SafeEntryStreamParser;

/**
 * Class SanitizeEntryParserData
 *
 * Listens to `GatherParserData` during dynamic `*EntryModel.php` compilation
 * and regenerates metadata fragments using `var_export()` so untrusted field
 * or stream metadata cannot inject PHP code into generated model files.
 */
class SanitizeEntryParserData
{
    /**
     * Handle the GatherParserData event.
     *
     * @param GatherParserData $event
     */
    public function handle(GatherParserData $event): void
    {
        $data   = $event->getData();
        $stream = $event->getStream();
        $parser = new SafeEntryStreamParser();

        $data->put('stream', $parser->parseStreamData($stream));
        $data->put('rules', $parser->parseRules($stream));
        $data->put('dates', $parser->parseDates($stream));
        $data->put('field_slugs', $parser->parseFieldSlugs($stream));
        $data->put('relationships', $parser->parseRelationships($stream));
        $data->put('translated_attributes', $parser->parseTranslatedAttributes($stream));
        $data->put('table', $parser->escapeSingleQuoted($stream->getEntryTableName()));
        $data->put('title', $parser->escapeSingleQuoted($stream->getTitleColumn()));
    }
}
