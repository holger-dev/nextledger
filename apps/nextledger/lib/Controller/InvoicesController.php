<?php

declare(strict_types=1);

namespace OCA\NextLedger\Controller;

use OCA\NextLedger\Db\CaseEntityMapper;
use OCA\NextLedger\Db\CompanyMapper;
use OCA\NextLedger\Db\CustomerMapper;
use OCA\NextLedger\Db\DunningMapper;
use OCA\NextLedger\Db\MailLogMapper;
use OCA\NextLedger\Db\FiscalYearMapper;
use OCA\NextLedger\Db\Income;
use OCA\NextLedger\Db\IncomeMapper;
use OCA\NextLedger\Db\Invoice;
use OCA\NextLedger\Db\InvoiceMapper;
use OCA\NextLedger\Service\ActiveCompanyService;
use OCA\NextLedger\Service\DocumentStorageService;
use OCA\NextLedger\Service\EmailSettingsService;
use OCA\NextLedger\Service\InvoicePdfService;
use OCA\NextLedger\Service\NumberGenerator;
use OCP\AppFramework\ApiController;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\Mail\IMailer;
use OCP\Mail\Provider\Address;
use OCP\Mail\Provider\Attachment;
use OCP\Mail\Provider\IManager as IMailProviderManager;
use OCP\Mail\Provider\IMessageSend;

class InvoicesController extends ApiController {
    public function __construct(
        string $appName,
        IRequest $request,
        private InvoiceMapper $invoiceMapper,
        private IncomeMapper $incomeMapper,
        private FiscalYearMapper $fiscalYearMapper,
        private NumberGenerator $numberGenerator,
        private InvoicePdfService $invoicePdfService,
        private IMailer $mailer,
        private EmailSettingsService $emailSettingsService,
        private IMailProviderManager $mailProviderManager,
        private CaseEntityMapper $caseMapper,
        private CustomerMapper $customerMapper,
        private CompanyMapper $companyMapper,
        private MailLogMapper $mailLogMapper,
        private DunningMapper $dunningMapper,
        private ActiveCompanyService $activeCompanyService,
        private DocumentStorageService $documentStorageService,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function list(?string $caseId = null, ?string $customerId = null): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();

        $caseFilter = null;
        if ($caseId !== null && $caseId !== '') {
            $caseFilter = (int)$caseId;
        }

        $customerFilter = null;
        if ($customerId !== null && $customerId !== '') {
            $customerFilter = (int)$customerId;
        }

        if ($caseFilter !== null) {
            $items = $this->invoiceMapper->findByCaseId($caseFilter, $companyId);
        } elseif ($customerFilter !== null) {
            $items = $this->invoiceMapper->findByCustomerId($customerFilter, $companyId);
        } else {
            $items = $this->invoiceMapper->findAllByCompanyId($companyId);
        }

        $data = array_map(fn(Invoice $invoice) => $this->entityToArray($invoice), $items);
        usort($data, static fn(array $a, array $b) => ($b['issueDate'] ?? 0) <=> ($a['issueDate'] ?? 0));

        return new JSONResponse($data);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function show(string $id): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $invoiceId = (int)$id;
        try {
            /** @var Invoice $invoice */
            $invoice = $this->invoiceMapper->findByIdAndCompanyId($invoiceId, $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }

        return new JSONResponse($this->entityToArray($invoice));
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function create(
        ?int $caseId = null,
        ?int $customerId = null,
        ?string $number = null,
        ?string $status = null,
        ?string $invoiceType = null,
        ?int $relatedOfferId = null,
        ?int $servicePeriodStart = null,
        ?int $servicePeriodEnd = null,
        ?int $issueDate = null,
        ?int $dueDate = null,
        ?string $greetingText = null,
        ?string $extraText = null,
        ?string $footerText = null,
        ?string $customFieldLabel = null,
        ?string $customFieldValue = null,
        ?int $subtotalCents = null,
        ?int $taxCents = null,
        ?int $totalCents = null,
        ?int $taxRateBp = null,
        ?bool $isSmallBusiness = null,
    ): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $activeYear = $this->fiscalYearMapper->findActive($companyId);
        if (!$activeYear) {
            return new JSONResponse(
                ['message' => 'Kein aktives Wirtschaftsjahr vorhanden.'],
                Http::STATUS_BAD_REQUEST
            );
        }
        if ($caseId === null) {
            return new JSONResponse(['message' => 'Vorgang erforderlich.'], Http::STATUS_BAD_REQUEST);
        }
        if (!$this->caseExistsInCompany($caseId, $companyId)) {
            return new JSONResponse(['message' => 'Vorgang nicht gefunden.'], Http::STATUS_BAD_REQUEST);
        }
        if ($customerId !== null && !$this->customerExistsInCompany($customerId, $companyId)) {
            return new JSONResponse(['message' => 'Kunde nicht gefunden.'], Http::STATUS_BAD_REQUEST);
        }

        $invoice = new Invoice();
        $invoice->setCompanyId($companyId);
        $invoice->setCaseId($caseId);
        $invoice->setCustomerId($customerId);
        $invoice->setNumber($number ?: $this->numberGenerator->nextInvoiceNumber());
        $invoice->setStatus($status ?: 'open');
        $invoice->setInvoiceType($invoiceType ?: 'standard');
        $invoice->setRelatedOfferId($relatedOfferId);
        $invoice->setServicePeriodStart($servicePeriodStart);
        $invoice->setServicePeriodEnd($servicePeriodEnd);
        $invoice->setIssueDate($issueDate ?? time());
        $invoice->setDueDate($dueDate);
        $invoice->setGreetingText($greetingText);
        $invoice->setExtraText($extraText);
        $invoice->setFooterText($footerText);
        $invoice->setCustomFieldLabel($customFieldLabel);
        $invoice->setCustomFieldValue($customFieldValue);
        $invoice->setSubtotalCents($subtotalCents);
        $invoice->setTaxCents($taxCents);
        $invoice->setTotalCents($totalCents);
        $invoice->setTaxRateBp($taxRateBp);
        $invoice->setIsSmallBusiness($isSmallBusiness ?? false);
        $invoice->setCreatedAt(time());
        $invoice->setUpdatedAt(time());

        $saved = $this->invoiceMapper->insert($invoice);
        $this->syncIncome($saved, $companyId);

        return new JSONResponse($this->entityToArray($saved));
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function update(
        string $id,
        ?int $caseId = null,
        ?int $customerId = null,
        ?string $number = null,
        ?string $status = null,
        ?string $invoiceType = null,
        ?int $relatedOfferId = null,
        ?int $servicePeriodStart = null,
        ?int $servicePeriodEnd = null,
        ?int $issueDate = null,
        ?int $dueDate = null,
        ?string $greetingText = null,
        ?string $extraText = null,
        ?string $footerText = null,
        ?string $customFieldLabel = null,
        ?string $customFieldValue = null,
        ?int $subtotalCents = null,
        ?int $taxCents = null,
        ?int $totalCents = null,
        ?int $taxRateBp = null,
        ?bool $isSmallBusiness = null,
    ): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $invoiceId = (int)$id;
        try {
            /** @var Invoice $invoice */
            $invoice = $this->invoiceMapper->findByIdAndCompanyId($invoiceId, $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }

        if ($caseId === null) {
            return new JSONResponse(['message' => 'Vorgang erforderlich.'], Http::STATUS_BAD_REQUEST);
        }
        if (!$this->caseExistsInCompany($caseId, $companyId)) {
            return new JSONResponse(['message' => 'Vorgang nicht gefunden.'], Http::STATUS_BAD_REQUEST);
        }
        if ($customerId !== null && !$this->customerExistsInCompany($customerId, $companyId)) {
            return new JSONResponse(['message' => 'Kunde nicht gefunden.'], Http::STATUS_BAD_REQUEST);
        }

        $invoice->setCompanyId($companyId);
        $invoice->setCaseId($caseId);
        $invoice->setCustomerId($customerId);
        if ($number !== null && $number !== '') {
            $invoice->setNumber($number);
        }
        $invoice->setStatus($status);
        $resolvedType = $invoiceType;
        if ($resolvedType === null || $resolvedType === '') {
            $resolvedType = $invoice->getInvoiceType() ?? 'standard';
        }
        $invoice->setInvoiceType($resolvedType);
        $invoice->setRelatedOfferId($relatedOfferId ?? $invoice->getRelatedOfferId());
        $invoice->setServicePeriodStart($servicePeriodStart ?? $invoice->getServicePeriodStart());
        $invoice->setServicePeriodEnd($servicePeriodEnd ?? $invoice->getServicePeriodEnd());
        $invoice->setIssueDate($issueDate);
        $invoice->setDueDate($dueDate);
        $invoice->setGreetingText($greetingText);
        $invoice->setExtraText($extraText);
        $invoice->setFooterText($footerText);
        $invoice->setCustomFieldLabel($customFieldLabel);
        $invoice->setCustomFieldValue($customFieldValue);
        $invoice->setSubtotalCents($subtotalCents);
        $invoice->setTaxCents($taxCents);
        $invoice->setTotalCents($totalCents);
        $invoice->setTaxRateBp($taxRateBp);
        $invoice->setIsSmallBusiness($isSmallBusiness ?? false);
        $invoice->setUpdatedAt(time());

        $saved = $this->invoiceMapper->update($invoice);
        $this->syncIncome($saved, $companyId);

        return new JSONResponse($this->entityToArray($saved));
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function destroy(string $id): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $invoiceId = (int)$id;
        try {
            /** @var Invoice $invoice */
            $invoice = $this->invoiceMapper->findByIdAndCompanyId($invoiceId, $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }

        $income = $this->incomeMapper->findByInvoiceId($invoiceId, $companyId);
        if ($income) {
            $this->incomeMapper->delete($income);
        }

        foreach ($this->dunningMapper->findByInvoiceId($invoiceId, $companyId) as $dunning) {
            $this->dunningMapper->delete($dunning);
        }

        $this->invoiceMapper->delete($invoice);
        return new JSONResponse(['status' => 'ok']);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    /**
     * Sidecar download for the ZUGFeRD CII-XML of an invoice.
     * Useful when the recipient requires pure XRechnung XML or when the
     * hybrid PDF/A-3 generation is not available on the host.
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function zugferdXml(string $id): Response {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $invoiceId = (int)$id;
        try {
            $this->invoiceMapper->findByIdAndCompanyId($invoiceId, $companyId);
            $result = $this->invoicePdfService->buildZugferdXml($invoiceId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        } catch (\Throwable $e) {
            return new JSONResponse(['message' => 'XML konnte nicht erzeugt werden.'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }
        return new DataDownloadResponse($result['content'], $result['filename'], 'application/xml');
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function pdf(string $id): Response {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $invoiceId = (int)$id;
        try {
            /** @var Invoice $invoice */
            $invoice = $this->invoiceMapper->findByIdAndCompanyId($invoiceId, $companyId);
            $result = $this->invoicePdfService->buildPdf($invoiceId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        } catch (\Throwable $e) {
            return new JSONResponse(['message' => 'PDF konnte nicht erzeugt werden.'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $this->documentStorageService->storeGeneratedPdf(
            (string)($invoice->getNumber() ?: ('invoice-' . $invoice->getId())),
            $invoice->getIssueDate(),
            $result['content'],
            'invoice'
        );

        return new DataDownloadResponse(
            $result['content'],
            $result['filename'],
            'application/pdf'
        );
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function sendEmail(string $id, ?array $to = null, ?string $subject = null, ?string $body = null): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $invoiceId = (int)$id;
        try {
            /** @var Invoice $invoice */
            $invoice = $this->invoiceMapper->findByIdAndCompanyId($invoiceId, $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }

        $params = $this->request->getParams();
        $to = $to ?? $params['to'] ?? [];
        $subject = $subject ?? $params['subject'] ?? '';
        $body = $body ?? $params['body'] ?? '';

        $recipients = $this->normalizeRecipients($to);
        if (empty($recipients)) {
            return new JSONResponse(['message' => 'Keine gültigen Empfänger gefunden.'], Http::STATUS_BAD_REQUEST);
        }

        $mailAttachment = $this->resolveMailAttachmentSetting($companyId);
        $attachments = [];
        try {
            if ($mailAttachment === 'pdf' || $mailAttachment === 'both') {
                $pdf = $this->invoicePdfService->buildPdf($invoice->getId());
                $this->documentStorageService->storeGeneratedPdf(
                    (string)($invoice->getNumber() ?: ('invoice-' . $invoice->getId())),
                    $invoice->getIssueDate(),
                    $pdf['content'],
                    'invoice'
                );
                $attachments[] = [
                    'filename' => $pdf['filename'],
                    'content' => $pdf['content'],
                    'mime' => 'application/pdf',
                ];
            }
            if ($mailAttachment === 'xml' || $mailAttachment === 'both') {
                $xml = $this->invoicePdfService->buildZugferdXml($invoice->getId());
                $attachments[] = [
                    'filename' => $xml['filename'],
                    'content' => $xml['content'],
                    'mime' => 'application/xml',
                ];
            }
        } catch (\Throwable $e) {
            return new JSONResponse(['message' => 'Anhang konnte nicht erzeugt werden: ' . $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        if (empty($attachments)) {
            return new JSONResponse(['message' => 'Es wurde keine Datei zum Anhängen erzeugt.'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        try {
            $this->sendWithAttachments($recipients, (string)$subject, (string)$body, $attachments);
        } catch (\Throwable $e) {
            $this->logMailAttempt($companyId, 'invoice', $invoice, $recipients, (string)$subject, 'failed', $e->getMessage());
            // Surface the underlying mailer/SMTP error (e.g. gateway rejections
            // like "554 blocked file type") so users can diagnose it in the UI.
            return new JSONResponse(
                ['message' => 'E-Mail konnte nicht gesendet werden: ' . mb_substr($e->getMessage(), 0, 300)],
                Http::STATUS_INTERNAL_SERVER_ERROR
            );
        }

        $this->logMailAttempt($companyId, 'invoice', $invoice, $recipients, (string)$subject, 'sent', null);
        return new JSONResponse(['status' => 'sent']);
    }

    private function logMailAttempt(
        int $companyId,
        string $documentType,
        object $document,
        array $recipients,
        string $subject,
        string $status,
        ?string $error,
    ): void {
        try {
            $this->mailLogMapper->record(
                $companyId,
                $documentType,
                (int)$document->getId(),
                (string)($document->getNumber() ?? ''),
                $recipients,
                $subject,
                $status,
                $error
            );
        } catch (\Throwable $e) {
            // logging must never break the send flow
        }
    }

    private function resolveMailAttachmentSetting(int $companyId): string {
        try {
            /** @var \OCA\NextLedger\Db\Company $entity */
            $entity = $this->companyMapper->find($companyId);
            $mode = strtolower(trim((string)($entity->getMailAttachment() ?? 'pdf')));
            return in_array($mode, ['pdf', 'xml', 'both'], true) ? $mode : 'pdf';
        } catch (\Throwable $e) {
            return 'pdf';
        }
    }

    private function syncIncome(Invoice $invoice, int $companyId): void {
        $income = $this->incomeMapper->findByInvoiceId($invoice->getId(), $companyId);
        $year = null;
        if ($invoice->getIssueDate()) {
            $year = $this->fiscalYearMapper->findByDate($invoice->getIssueDate(), $companyId);
        }
        if (!$year) {
            $year = $this->fiscalYearMapper->findActive($companyId);
        }

        $description = $invoice->getNumber() ? 'Rechnung ' . $invoice->getNumber() : 'Rechnung';
        $status = $invoice->getStatus() ?: 'open';

        if ($income) {
            $income->setCompanyId($companyId);
            $income->setFiscalYearId($year?->getId());
            $income->setAmountCents($invoice->getTotalCents());
            $income->setStatus($status);
            $income->setBookedAt($invoice->getIssueDate());
            $income->setName($description);
            $income->setDescription($description);
            $income->setUpdatedAt(time());
            $this->incomeMapper->update($income);
            return;
        }

        $income = new Income();
        $income->setCompanyId($companyId);
        $income->setFiscalYearId($year?->getId());
        $income->setInvoiceId($invoice->getId());
        $income->setAmountCents($invoice->getTotalCents());
        $income->setStatus($status);
        $income->setBookedAt($invoice->getIssueDate());
        $income->setName($description);
        $income->setDescription($description);
        $income->setCreatedAt(time());
        $income->setUpdatedAt(time());
        $this->incomeMapper->insert($income);
    }

    private function caseExistsInCompany(int $caseId, int $companyId): bool {
        try {
            $this->caseMapper->findByIdAndCompanyId($caseId, $companyId);
            return true;
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return false;
        }
    }

    private function customerExistsInCompany(int $customerId, int $companyId): bool {
        try {
            $this->customerMapper->findByIdAndCompanyId($customerId, $companyId);
            return true;
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return false;
        }
    }

    private function normalizeRecipients(mixed $value): array {
        if (is_string($value)) {
            $value = array_map('trim', explode(',', $value));
        }

        if (!is_array($value)) {
            return [];
        }

        $recipients = [];
        foreach ($value as $entry) {
            $email = trim((string)$entry);
            if ($email === '') {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients[] = $email;
            }
        }

        return array_values(array_unique($recipients));
    }

    /**
     * @param array<int, array{filename: string, content: string, mime: string}> $attachments
     */
    private function sendWithAttachments(array $recipients, string $subject, string $body, array $attachments): void {
        $delivery = $this->emailSettingsService->getDeliveryConfig();
        if ($delivery['mode'] === 'nextcloud_mail') {
            $this->sendWithMailProvider(
                $recipients,
                $subject,
                $body,
                $attachments,
                (string)$delivery['providerId'],
                (string)$delivery['serviceId']
            );
            return;
        }

        $message = $this->mailer->createMessage();
        $message->setTo($recipients);
        $message->setSubject($subject);
        $message->setPlainBody($body);

        $emails = $this->emailSettingsService->getEffectiveEmails();
        if (!empty($emails['fromEmail'])) {
            $message->setFrom([$emails['fromEmail']]);
        }
        if (!empty($emails['replyToEmail'])) {
            $message->setReplyTo([$emails['replyToEmail']]);
        }

        // Attach from memory with an explicit, clean filename and MIME type.
        // (Attaching via temp-file path leaked the uniqid()-based temp name —
        // including its embedded dot — as the attachment filename, which some
        // mail gateways reject as a blocked file type, e.g. SMTP 554 5.7.1.)
        foreach ($attachments as $att) {
            $attachment = $this->mailer->createAttachment(
                $att['content'],
                $this->sanitizeAttachmentFilename($att['filename']),
                $att['mime']
            );
            $message->attach($attachment);
        }
        // IMailer::send() does not throw when the mail server rejects a message,
        // it returns the failed recipients (the reason is in the Nextcloud log).
        $failedRecipients = $this->mailer->send($message);
        if (!empty($failedRecipients)) {
            throw new \RuntimeException(
                'Der Mailserver hat die Nachricht nicht angenommen (' . implode(', ', $failedRecipients) . '). Details stehen im Nextcloud-Protokoll.'
            );
        }
    }

    private function sanitizeAttachmentFilename(string $filename): string {
        $clean = preg_replace('/[^a-zA-Z0-9._-]+/', '_', trim($filename)) ?: 'attachment';
        // collapse consecutive dots so gateways never see a double extension
        $clean = preg_replace('/\.{2,}/', '.', $clean) ?: 'attachment';
        return trim($clean, '._-') ?: 'attachment';
    }

    /**
     * @param array<int, array{filename: string, content: string, mime: string}> $attachments
     */
    private function sendWithMailProvider(
        array $recipients,
        string $subject,
        string $body,
        array $attachments,
        string $providerId,
        string $serviceId
    ): void {
        $userId = $this->emailSettingsService->getCurrentUserId();
        if ($userId === null || $serviceId === '') {
            throw new \RuntimeException('Mail provider configuration is incomplete');
        }

        $service = $this->mailProviderManager->findServiceById($userId, $serviceId, $providerId ?: null);
        if (!$service instanceof IMessageSend || !$service->capable('MessageSend')) {
            throw new \RuntimeException('Selected mail provider service can not send messages');
        }

        $message = $service->initiateMessage();
        $message->setTo(...array_map(static fn(string $email) => new Address($email), $recipients));
        $message->setSubject($subject);
        $message->setBodyPlain($body);

        $primaryAddress = trim((string)($service->getPrimaryAddress()?->getAddress() ?: ''));
        $overrides = $this->emailSettingsService->getConfiguredOverrides();
        $fromEmail = trim((string)($overrides['fromEmail'] ?? ''));
        $replyToEmail = trim((string)($overrides['replyToEmail'] ?? ''));
        if ($fromEmail === '') {
            $fromEmail = $primaryAddress;
        }
        if ($replyToEmail === '') {
            $replyToEmail = $primaryAddress;
        }

        if ($fromEmail !== '') {
            $message->setFrom(new Address($fromEmail));
        }
        if ($replyToEmail !== '') {
            $message->setReplyTo(new Address($replyToEmail));
        }

        $providerAttachments = array_map(
            fn(array $a) => new Attachment($a['content'], $this->sanitizeAttachmentFilename($a['filename']), $a['mime']),
            $attachments
        );
        $message->setAttachments(...$providerAttachments);
        $service->sendMessage($message);
    }

    private function entityToArray(object $entity): array {
        if (method_exists($entity, 'jsonSerialize')) {
            /** @var array $data */
            $data = $entity->jsonSerialize();
            return $data;
        }

        return get_object_vars($entity);
    }
}
