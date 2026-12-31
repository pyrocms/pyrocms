<?php namespace App\Security\Entry;

use Anomaly\Streams\Platform\Assignment\Contract\AssignmentInterface;
use Anomaly\Streams\Platform\Field\Contract\FieldInterface;
use Anomaly\Streams\Platform\Model\EloquentModel;
use Anomaly\Streams\Platform\Stream\Contract\StreamInterface;

/**
 * Class SafeEntryStreamParser
 *
 * Generates PHP literal representations for dynamically compiled EntryModel
 * files using `var_export()` so backslashes, single quotes, and NUL bytes in
 * stream/field/assignment/translation metadata cannot break out of string
 * literals and inject executable PHP code.
 */
class SafeEntryStreamParser
{
    /**
     * Parse the stream metadata array safely.
     *
     * @param  StreamInterface $stream
     * @return string
     */
    public function parseStreamData(StreamInterface $stream): string
    {
        $string = '[';

        $this->parseStream($stream, $string);
        $this->parseAssignments($stream, $string);
        $this->parseTranslations($stream, $string);

        $string .= "\n]";

        return $string;
    }

    /**
     * Parse entry validation rules safely.
     *
     * @param  StreamInterface $stream
     * @return string
     */
    public function parseRules(StreamInterface $stream): string
    {
        $string = '[';

        foreach ($stream->getAssignments() as $assignment) {
            $rules = [];

            if ($assignment->isRequired()) {
                $rules[] = 'required';
            }

            if ($assignment->isUnique()) {
                $rules[] = 'unique:' . $stream->getEntryTableName() . ',' . $assignment->getColumnName();
            }

            $exportedRules = $this->exportString(implode('|', array_filter($rules)));
            $exportedSlug  = $this->exportString($assignment->getFieldSlug());

            $string .= "\n        {$exportedSlug} => {$exportedRules},";
        }

        $string .= "\n]";

        return $string;
    }

    /**
     * Parse date assignment slugs safely.
     *
     * @param  StreamInterface $stream
     * @return string
     */
    public function parseDates(StreamInterface $stream): string
    {
        $dates = ["'created_at'", "'updated_at'"];

        foreach ($stream->getDateAssignments() as $assignment) {
            $dates[] = $this->exportString($assignment->getFieldSlug());
        }

        if ($stream->isTrashable()) {
            $dates[] = "'deleted_at'";
        }

        return '[' . implode(', ', $dates) . ']';
    }

    /**
     * Parse assignment field slugs safely.
     *
     * @param  StreamInterface $stream
     * @return string
     */
    public function parseFieldSlugs(StreamInterface $stream): string
    {
        $string = '[';

        foreach ($stream->getAssignmentFieldSlugs() as $slug) {
            $string .= "\n        " . $this->exportString($slug) . ',';
        }

        $string .= "\n]";

        return $string;
    }

    /**
     * Parse relationship field slugs safely.
     *
     * @param  StreamInterface $stream
     * @return string
     */
    public function parseRelationships(StreamInterface $stream): string
    {
        $relationships = [];

        foreach ($stream->getRelationshipAssignments() as $assignment) {
            $relationships[] = $this->exportString($assignment->getFieldSlug());
        }

        return '[' . implode(', ', $relationships) . ']';
    }

    /**
     * Parse translated attributes declaration safely.
     *
     * @param  StreamInterface $stream
     * @return string|null
     */
    public function parseTranslatedAttributes(StreamInterface $stream): ?string
    {
        if (!$stream->isTranslatable()) {
            return null;
        }

        $assignments = $stream->getTranslatableAssignments();

        if ($assignments->isEmpty()) {
            return null;
        }

        $slugs = array_map(
            function ($slug) {
                return $this->exportString($slug);
            },
            $assignments->fieldSlugs()
        );

        return 'protected $translatedAttributes = [' . implode(', ', $slugs) . '];';
    }

    /**
     * Escape a scalar embedded inside single quotes in `entry.stub`.
     *
     * @param  mixed $value
     * @return string
     */
    public function escapeSingleQuoted($value): string
    {
        return addcslashes((string) $value, "\\'");
    }

    /**
     * Export a string as a safe PHP literal.
     *
     * @param  mixed $value
     * @return string
     */
    protected function exportString($value): string
    {
        return var_export((string) $value, true);
    }

    /**
     * Export a value as a safe PHP scalar literal.
     *
     * @param  mixed $value
     * @return string
     */
    protected function exportValue($value): string
    {
        if (is_array($value)) {
            $value = serialize($value);
        }

        if (is_object($value)) {
            $value = (string) $value;
        }

        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return var_export($value, true);
        }

        if (is_string($value) && preg_match('/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/', $value)) {
            return $value;
        }

        return var_export((string) $value, true);
    }

    /**
     * Parse stream attributes.
     *
     * @param StreamInterface $stream
     * @param string          $string
     */
    protected function parseStream(StreamInterface $stream, string &$string): void
    {
        foreach ($stream->getAttributes() as $key => $value) {
            $exportedKey   = $this->exportString($key);
            $exportedValue = $this->exportString($value);

            $string .= "\n{$exportedKey} => {$exportedValue},";
        }
    }

    /**
     * Parse stream assignments.
     *
     * @param StreamInterface $stream
     * @param string          $string
     */
    protected function parseAssignments(StreamInterface $stream, string &$string): void
    {
        $string .= "\n'assignments' => [";

        foreach ($stream->getAssignments() as $assignment) {
            $this->parseAssignment($assignment, $string);
        }

        $string .= "\n],";
    }

    /**
     * Parse an assignment entry.
     *
     * @param AssignmentInterface $assignment
     * @param string              $string
     */
    protected function parseAssignment(AssignmentInterface $assignment, string &$string): void
    {
        $string .= "\n[";

        foreach ($assignment->getAttributes() as $key => $value) {
            $value         = $assignment->getAttribute($key);
            $exportedKey   = $this->exportString($key);
            $exportedValue = $this->exportValue($value);

            $string .= "\n{$exportedKey} => {$exportedValue},";
        }

        $this->parseField($assignment->getField(), $string);
        $this->parseTranslations($assignment, $string);

        $string .= "\n],";
    }

    /**
     * Parse an assignment field.
     *
     * @param FieldInterface $field
     * @param string         $string
     */
    protected function parseField(FieldInterface $field, string &$string): void
    {
        $string .= "\n'field' => [";

        foreach ($field->getAttributes() as $key => $value) {
            $value = $field->getAttribute($key);

            if (is_array($value)) {
                $value = serialize($value);
            }

            $exportedKey   = $this->exportString($key);
            $exportedValue = $this->exportString($value);

            $string .= "\n{$exportedKey} => {$exportedValue},";
        }

        $this->parseTranslations($field, $string);

        $string .= "\n],";
    }

    /**
     * Parse a model's translations.
     *
     * @param EloquentModel $model
     * @param string        $string
     */
    protected function parseTranslations(EloquentModel $model, string &$string): void
    {
        $string .= "\n'translations' => [";

        foreach ($model->getTranslations() as $translation) {
            $this->parseTranslation($translation, $string);
        }

        $string .= "\n],";
    }

    /**
     * Parse a translation record.
     *
     * @param EloquentModel $translation
     * @param string        $string
     */
    protected function parseTranslation(EloquentModel $translation, string &$string): void
    {
        $string .= "\n[";

        foreach ($translation->getAttributes() as $key => $value) {
            $value         = $translation->getAttribute($key);
            $exportedKey   = $this->exportString($key);
            $exportedValue = $this->exportValue($value);

            $string .= "\n{$exportedKey} => {$exportedValue},";
        }

        $string .= "\n],";
    }
}
