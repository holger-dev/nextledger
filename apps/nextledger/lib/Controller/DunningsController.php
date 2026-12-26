<?php

declare(strict_types=1);

namespace OCA\NextLedger\Controller;

use OCA\NextLedger\Db\Dunning;
use OCA\NextLedger\Db\DunningMapper;
use OCA\NextLedger\Db\Invoice;
use OCA\NextLedger\Db\InvoiceMapper;
use OCA\NextLedger\Db\MailLogMapper;
use OCA\NextLedger\Service\ActiveCompanyService;
use OCA\NextLedger\Service\DocumentStorageService;
use OCA\NextLedger\Service\DunningPdfService;
use OCA\NextLedger\Service\EmailSettingsService;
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

/**
 * Dunning (Mahnwesen): payment reminders and dunning notices per invoice.
 */
class DunningsController extends ApiController {
    private const MAX_LEVEL = 3;

    public function __construct(
        string $appName,
        IRequest $request,
        private DunningMapper $dunningMapper,
        private InvoiceMapper $invoiceMapper,
        private DunningPdfService $dunningPdfService,
        private IMailer $mailer,
        private EmailSettingsService $emailSettingsService,
        private IMailProviderManager $mailProviderManager,
        private MailLogMapper $mailLogMapper,
        private ActiveCompanyService $activeCompanyService,
        private DocumentStorageService $documentStorageService,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function list(string $invoiceId): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $id = (int)$invoiceId;
        try {
            $this->invoiceMapper->findByIdAndCompanyId($id, $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        $items = $this->dunningMapper->findByInvoiceId($id, $companyId);
        return new JSONResponse(array_map(fn(Dunning $d) => $this->entityToArray($d), $items));
    }

    /**
     * Dunning summary for all invoices of the active company
     * (used for badges in the invoice list).
     *
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function summary(): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        return new JSONResponse($this->dunningMapper->summaryByCompanyId($companyId));
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function create(
        string $invoiceId,
        ?int $level = null,
        ?int $issueDate = null,
        ?int $deadline = null,
        ?int $feeCents = null,
        ?string $note = null,
    ): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        $id = (int)$invoiceId;
        try {
            /** @var Invoice $invoice */
            $invoice = $this->invoiceMapper->findByIdAndCompanyId($id, $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Rechnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }

        if ($invoice->getStatus() === 'paid') {
            return new JSONResponse(['message' => 'Rechnung ist bereits bezahlt.'], Http::STATUS_BAD_REQUEST);
        }

        $currentMax = $this->dunningMapper->maxLevelForInvoice($id, $companyId);
        $resolvedLevel = $level !== null ? max(1, min(self::MAX_LEVEL, $level)) : min(self::MAX_LEVEL, $currentMax + 1);
        if ($level === null && $currentMax >= self::MAX_LEVEL) {
            return new JSONResponse(['message' => 'Höchste Mahnstufe bereits erreicht.'], Http::STATUS_BAD_REQUEST);
        }

        $dunning = new Dunning();
        $dunning->setCompanyId($companyId);
        $dunning->setInvoiceId($id);
        $dunning->setLevel($resolvedLevel);
        $dunning->setIssueDate($issueDate ?? time());
        $dunning->setDeadline($deadline);
        $dunning->setFeeCents($feeCents !== null ? max(0, $feeCents) : null);
        $dunning->setNote($note);
        $dunning->setCreatedAt(time());

        /** @var Dunning $saved */
        $saved = $this->dunningMapper->insert($dunning);
        return new JSONResponse($this->entityToArray($saved));
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function destroy(string $id): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        try {
            /** @var Dunning $dunning */
            $dunning = $this->dunningMapper->findByIdAndCompanyId((int)$id, $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Mahnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }
        $this->dunningMapper->delete($dunning);
        return new JSONResponse(['status' => 'ok']);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function pdf(string $id): Response {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        try {
            /** @var Dunning $dunning */
            $dunning = $this->dunningMapper->findByIdAndCompanyId((int)$id, $companyId);
            $result = $this->dunningPdfService->buildPdf($dunning);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Mahnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        } catch (\Throwable $e) {
            return new JSONResponse(['message' => 'PDF konnte nicht erzeugt werden.'], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $this->documentStorageService->storeGeneratedPdf(
            pathinfo($result['filename'], PATHINFO_FILENAME),
            $dunning->getIssueDate(),
            $result['content'],
            'dunning'
        );

        return new DataDownloadResponse($result['content'], $result['filename'], 'application/pdf');
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function sendEmail(string $id, ?array $to = null, ?string $subject = null, ?string $body = null): JSONResponse {
        $companyId = $this->activeCompanyService->getActiveCompanyId();
        try {
            /** @var Dunning $dunning */
            $dunning = $this->dunningMapper->findByIdAndCompanyId((int)$id, $companyId);
            /** @var Invoice $invoice */
            $invoice = $this->invoiceMapper->findByIdAndCompanyId((int)$dunning->getInvoiceId(), $companyId);
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return new JSONResponse(['message' => 'Mahnung nicht gefunden.'], Http::STATUS_NOT_FOUND);
        }

        $params = $this->request->getParams();
        $to = $to ?? $params['to'] ?? [];
        $subject = $subject ?? $params['subject'] ?? '';
        $body = $body ?? $params['body'] ?? '';

        $recipients = $this->normalizeRecipients($to);
        if (empty($recipients)) {
            return new JSONResponse(['message' => 'Keine gültigen Empfänger gefunden.'], Http::STATUS_BAD_REQUEST);
        }

        try {
            $pdf = $this->dunningPdfService->buildPdf($dunning);
        } catch (\Throwable $e) {
            return new JSONResponse(['message' => 'Anhang konnte nicht erzeugt werden: ' . $e->getMessage()], Http::STATUS_INTERNAL_SERVER_ERROR);
        }

        $attachments = [[
            'filename' => $pdf['filename'],
            'content' => $pdf['content'],
            'mime' => 'application/pdf',
        ]];

        $documentNumber = sprintf('%s (M%d)', (string)($invoice->getNumber() ?? ''), (int)$dunning->getLevel());

        try {
            $this->sendWithAttachments($recipients, (string)$subject, (string)$body, $attachments);
        } catch (\Throwable $e) {
            $this->logMailAttempt($companyId, (int)$dunning->getId(), $documentNumber, $recipients, (string)$subject, 'failed', $e->getMessage());
            return new JSONResponse(
                ['message' => 'E-Mail konnte nicht gesendet werden: ' . mb_substr($e->getMessage(), 0, 300)],
                Http::STATUS_INTERNAL_SERVER_ERROR
            );
        }

        $this->logMailAttempt($companyId, (int)$dunning->getId(), $documentNumber, $recipients, (string)$subject, 'sent', null);
        return new JSONResponse(['status' => 'sent']);
    }

    private function logMailAttempt(
        int $companyId,
        int $dunningId,
        string $documentNumber,
        array $recipients,
        string $subject,
        string $status,
        ?string $error,
    ): void {
        try {
            $this->mailLogMapper->record(
                $companyId,
                'dunning',
                $dunningId,
                $documentNumber,
                $recipients,
                $subject,
                $status,
                $error
            );
        } catch (\Throwable $e) {
            // logging must never break the send flow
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
