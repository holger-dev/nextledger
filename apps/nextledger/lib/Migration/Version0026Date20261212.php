<?php

declare(strict_types=1);

namespace OCA\NextLedger\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * NextLedger 1.8.0 — dunning (Mahnwesen).
 *
 * Adds the nl_dunning table (one row per dunning notice: payment reminder,
 * first and second dunning letter) and per-company dunning text templates
 * on nl_texts.
 */
class Version0026Date20261212 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();

        if (!$schema->hasTable('nl_dunning')) {
            $table = $schema->createTable('nl_dunning');
            $table->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
            $table->addColumn('company_id', 'integer', ['notnull' => true]);
            $table->addColumn('invoice_id', 'integer', ['notnull' => true]);
            // 1 = Zahlungserinnerung, 2 = 1. Mahnung, 3 = 2. Mahnung
            $table->addColumn('level', 'integer', ['notnull' => true, 'default' => 1]);
            $table->addColumn('issue_date', 'integer', ['notnull' => false]);
            $table->addColumn('deadline', 'integer', ['notnull' => false]);
            $table->addColumn('fee_cents', 'integer', ['notnull' => false]);
            $table->addColumn('note', 'text', ['notnull' => false]);
            $table->addColumn('created_at', 'integer', ['notnull' => false]);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['company_id', 'invoice_id'], 'nl_dunning_company_invoice');
        }

        if ($schema->hasTable('nl_texts')) {
            $texts = $schema->getTable('nl_texts');
            foreach ([
                'dunning_text_1',
                'dunning_text_2',
                'dunning_text_3',
                'dunning_email_subject',
                'dunning_email_body',
            ] as $column) {
                if (!$texts->hasColumn($column)) {
                    $texts->addColumn($column, 'text', ['notnull' => false]);
                }
            }
        }

        return $schema;
    }
}
