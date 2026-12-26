<?php

declare(strict_types=1);

namespace OCA\NextLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * NextLedger 1.8.1 — add the dunning text columns that 1.8.0 missed.
 *
 * Version0026 looked for a table "nl_texts" that does not exist, so the
 * columns were silently skipped and saving Settings → Texte failed.
 * The level columns have no underscore before the digit because
 * Entity::propertyToColumn() maps "dunningText1" to "dunning_text1".
 */
class Version0027Date20261226 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $table = $schema->getTable('nl_settings_texts');

        foreach ([
            'dunning_text1',
            'dunning_text2',
            'dunning_text3',
            'dunning_email_subject',
            'dunning_email_body',
        ] as $column) {
            if (!$table->hasColumn($column)) {
                $table->addColumn($column, 'text', ['notnull' => false]);
            }
        }

        return $schema;
    }
}
