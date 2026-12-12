<?php

declare(strict_types=1);

namespace OCA\NextLedger\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class DunningMapper extends BaseMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'nl_dunning', Dunning::class);
    }

    /**
     * @return Dunning[]
     */
    public function findByInvoiceId(int $invoiceId, int $companyId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->tableName)
            ->where($qb->expr()->eq('invoice_id', $qb->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
            ->orderBy('level', 'ASC')
            ->addOrderBy('id', 'ASC');

        return $this->findEntities($qb);
    }

    /**
     * Highest dunning level that already exists for an invoice (0 = none).
     */
    public function maxLevelForInvoice(int $invoiceId, int $companyId): int {
        $entries = $this->findByInvoiceId($invoiceId, $companyId);
        $max = 0;
        foreach ($entries as $entry) {
            $max = max($max, (int)$entry->getLevel());
        }
        return $max;
    }

    /**
     * Summary per invoice for the invoice list:
     * invoiceId => ['count' => int, 'maxLevel' => int, 'lastIssueDate' => ?int, 'lastDeadline' => ?int].
     *
     * @return array<int, array{count: int, maxLevel: int, lastIssueDate: ?int, lastDeadline: ?int}>
     */
    public function summaryByCompanyId(int $companyId): array {
        /** @var Dunning[] $entries */
        $entries = $this->findAllByCompanyId($companyId);
        $summary = [];
        foreach ($entries as $entry) {
            $invoiceId = (int)$entry->getInvoiceId();
            if (!isset($summary[$invoiceId])) {
                $summary[$invoiceId] = [
                    'count' => 0,
                    'maxLevel' => 0,
                    'lastIssueDate' => null,
                    'lastDeadline' => null,
                ];
            }
            $summary[$invoiceId]['count']++;
            if ((int)$entry->getLevel() >= $summary[$invoiceId]['maxLevel']) {
                $summary[$invoiceId]['maxLevel'] = (int)$entry->getLevel();
                $summary[$invoiceId]['lastIssueDate'] = $entry->getIssueDate();
                $summary[$invoiceId]['lastDeadline'] = $entry->getDeadline();
            }
        }
        return $summary;
    }
}
