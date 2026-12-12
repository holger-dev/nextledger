<?php

declare(strict_types=1);

namespace OCA\NextLedger\Db;

use OCP\AppFramework\Db\Entity;

/**
 * A single dunning notice for an invoice.
 * Level 1 = Zahlungserinnerung, 2 = 1. Mahnung, 3 = 2. Mahnung.
 */
class Dunning extends Entity {
    public $id;
    public $companyId;
    public $invoiceId;
    public $level;
    public $issueDate;
    public $deadline;
    public $feeCents;
    public $note;
    public $createdAt;

    public function __construct() {
        $this->addType('companyId', 'integer');
        $this->addType('invoiceId', 'integer');
        $this->addType('level', 'integer');
        $this->addType('issueDate', 'integer');
        $this->addType('deadline', 'integer');
        $this->addType('feeCents', 'integer');
        $this->addType('note', 'text');
        $this->addType('createdAt', 'integer');
    }
}
