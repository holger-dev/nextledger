<?php

declare(strict_types=1);

namespace OCA\NextLedger\Service;

use Dompdf\Dompdf;
use Dompdf\Options;
use OCA\NextLedger\Db\Company;
use OCA\NextLedger\Db\CompanyMapper;
use OCA\NextLedger\Db\Customer;
use OCA\NextLedger\Db\CustomerMapper;
use OCA\NextLedger\Db\Dunning;
use OCA\NextLedger\Db\Invoice;
use OCA\NextLedger\Db\InvoiceMapper;
use OCA\NextLedger\Db\MiscSetting;
use OCA\NextLedger\Db\MiscSettingMapper;
use OCA\NextLedger\Db\Texts;
use OCA\NextLedger\Db\TextsMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use RuntimeException;

/**
 * Renders dunning notices (Zahlungserinnerung / 1. Mahnung / 2. Mahnung) as
 * PDFs using the same per-company layout (logo, company block, fonts, footer)
 * as invoices and offers.
 */
class DunningPdfService {
    public function __construct(
        private InvoiceMapper $invoiceMapper,
        private CustomerMapper $customerMapper,
        private CompanyMapper $companyMapper,
        private TextsMapper $textsMapper,
        private MiscSettingMapper $miscSettingMapper,
        private DocumentLocaleService $documentLocaleService,
    ) {}

    /**
     * @return array{filename: string, content: string}
     */
    public function buildPdf(Dunning $dunning): array {
        /** @var Invoice $invoice */
        $invoice = $this->invoiceMapper->find((int)$dunning->getInvoiceId());
        $companyId = (int)$dunning->getCompanyId();
        $customer = $this->loadCustomer($invoice->getCustomerId(), $companyId);
        $company = $this->loadCompany($companyId);
        if ($company === null) {
            throw new RuntimeException('Firma nicht gefunden.');
        }
        $texts = $this->loadTexts($companyId);
        $misc = $this->loadMisc($companyId);

        $html = $this->renderHtml($dunning, $invoice, $customer, $company, $texts, $misc);
        $content = $this->renderPdf($html);

        $languageCode = $this->documentLocaleService->getCompanyLanguage($company);
        $stem = $this->sanitizeFilenamePart($this->t($languageCode, 'dunning_filename'));
        $number = $this->sanitizeFilenamePart((string)($invoice->getNumber() ?: $invoice->getId()));
        $filename = sprintf('%s-%s-M%d.pdf', $stem, $number, (int)$dunning->getLevel());

        return [
            'filename' => $filename,
            'content' => $content,
        ];
    }

    private function renderHtml(
        Dunning $dunning,
        Invoice $invoice,
        ?Customer $customer,
        Company $company,
        ?Texts $texts,
        ?MiscSetting $misc,
    ): string {
        $languageCode = $this->documentLocaleService->getCompanyLanguage($company);
        $level = max(1, min(3, (int)$dunning->getLevel()));

        $title = $this->t($languageCode, 'dunning_level_' . $level);
        $issueDate = $this->documentLocaleService->formatDate(
            $dunning->getIssueDate() ?: $dunning->getCreatedAt(),
            $languageCode
        );

        $layout = $this->getDocLayout($company);
        $companyBlock = $this->buildCompanyBlock($company, $layout);
        [$logoSize, $logoBlock] = $this->buildLogoBlock($company);
        $companyHeader = $this->buildCompanyHeader($logoSize, $logoBlock, $companyBlock, $layout);
        $bodyFontPx = $this->resolveFontSize($layout);

        $customerBlock = $customer
            ? sprintf(
                '%s<br>%s %s<br>%s %s<br>%s',
                $this->escape($customer->getCompany()),
                $this->escape($customer->getStreet()),
                $this->escape($customer->getHouseNumber()),
                $this->escape($customer->getZip()),
                $this->escape($customer->getCity()),
                $this->escape($customer->getContactName())
            )
            : '';

        // Intro: configured per-level text, else localized default. The default
        // starts lowercase and is preceded by the salutation line.
        $customIntro = trim((string)($this->customIntro($texts, $level) ?? ''));
        $introHtml = $customIntro !== ''
            ? sprintf('<p>%s</p>', nl2br($this->escape($customIntro)))
            : sprintf(
                '<p>%s</p><p>%s</p>',
                $this->escape($this->t($languageCode, 'dunning_salutation')),
                $this->escape($this->t($languageCode, 'dunning_intro_' . $level))
            );

        $noteHtml = '';
        $note = trim((string)($dunning->getNote() ?? ''));
        if ($note !== '') {
            $noteHtml = sprintf('<p>%s</p>', nl2br($this->escape($note)));
        }

        // Invoice reference table
        $openAmount = (int)($invoice->getTotalCents() ?? 0);
        $feeCents = (int)($dunning->getFeeCents() ?? 0);
        $amountDue = $openAmount + $feeCents;

        $referenceRows = sprintf(
            '<tr><td>%s</td><td>%s</td><td>%s</td><td style="text-align:right">%s</td></tr>',
            $this->escape((string)($invoice->getNumber() ?? '')),
            $this->documentLocaleService->formatDate($invoice->getIssueDate(), $languageCode),
            $this->documentLocaleService->formatDate($invoice->getDueDate(), $languageCode),
            $this->formatMoney($openAmount, $company, $languageCode)
        );

        $feeLine = $feeCents > 0
            ? sprintf(
                '<p>%s: %s</p>',
                $this->escape($this->t($languageCode, 'dunning_fee')),
                $this->formatMoney($feeCents, $company, $languageCode)
            )
            : '';

        $deadlineLine = $dunning->getDeadline()
            ? sprintf(
                '<p><strong>%s:</strong> %s</p>',
                $this->escape($this->t($languageCode, 'new_deadline')),
                $this->documentLocaleService->formatDate($dunning->getDeadline(), $languageCode)
            )
            : '';

        $footerText = $texts?->getFooterText() ?? '';
        $greetingFormula = trim((string)($texts?->getClosingGreeting() ?? ''))
            ?: $this->t($languageCode, 'closing_greeting');
        $signatureName = trim((string)($texts?->getSignatureName() ?? ''))
            ?: (string)($company->getOwnerName() ?? '');
        $closingBlock = $signatureName !== ''
            ? sprintf(
                '<p>%s</p><p>&nbsp;</p><p>%s</p>',
                $this->escape($greetingFormula),
                $this->escape($signatureName)
            )
            : sprintf('<p>%s</p>', $this->escape($greetingFormula));

        $bankParts = [];
        if ($misc?->getBankName()) {
            $bankParts[] = $this->t($languageCode, 'bank') . ': ' . $this->escape($misc->getBankName());
        }
        if ($misc?->getIban()) {
            $bankParts[] = 'IBAN: ' . $this->escape($misc->getIban());
        }
        if ($misc?->getBic()) {
            $bankParts[] = 'BIC: ' . $this->escape($misc->getBic());
        }
        if ($misc?->getAccountHolder()) {
            $bankParts[] = $this->t($languageCode, 'account_holder') . ': ' . $this->escape($misc->getAccountHolder());
        }
        $bankInfo = $bankParts ? sprintf('<p>%s</p>', implode(' | ', $bankParts)) : '';

        return sprintf(
            '<html><head><meta charset="UTF-8"><style>
                @page { margin: 32px 32px 120px 32px; }
                body { font-family: Helvetica, Arial, sans-serif; font-size: %dpx; color: #1f2933; margin: 0; }
                .header { width: 100%%; border-collapse: collapse; }
                .header td { vertical-align: top; padding: 0; }
                .company { text-align: right; font-size: 13px; line-height: 1.4; }
                .customer { margin-top: 18px; font-size: 13px; line-height: 1.4; }
                h1 { font-size: 20px; margin: 24px 0 8px; }
                .logo-small { max-height: 32px; max-width: 220px; }
                .logo-medium { max-height: 64px; max-width: 260px; }
                .logo-large { max-height: 110px; max-width: 100%%; display: block; }
                .logo-banner { width: 100%%; text-align: left; margin-bottom: 14px; }
                table.items { width: 100%%; border-collapse: collapse; margin-top: 12px; }
                table.items th, table.items td { border-bottom: 1px solid #e5e7eb; padding: 8px 4px; vertical-align: top; }
                table.items th { text-align: left; background: #f3f4f6; }
                .totals { margin-top: 12px; text-align: right; }
                .footer { position: fixed; left: 0; right: 0; bottom: -94px; font-size: 10px; color: #4b5563; border-top: 1px solid #d1d5db; padding-top: 8px; line-height: 1.35; text-align: center; }
                .footer p { margin: 0 0 4px; }
            </style></head><body>
            <div class="footer">
              <p>%s</p>
              %s
            </div>
            %s
            <div class="customer">%s</div>
            <h1>%s</h1>
            <p><strong>%s:</strong> %s</p>
            %s
            <table class="items">
              <thead>
                <tr>
                  <th>%s</th>
                  <th>%s</th>
                  <th>%s</th>
                  <th style="text-align:right">%s</th>
                </tr>
              </thead>
              <tbody>%s</tbody>
            </table>
            <div class="totals">
              %s
              <p><strong>%s: %s</strong></p>
            </div>
            %s
            %s
            %s
            </body></html>',
            $bodyFontPx,
            nl2br($this->escape($footerText)),
            $bankInfo,
            $companyHeader,
            $customerBlock,
            $this->escape($title),
            $this->escape($this->t($languageCode, 'date')),
            $issueDate,
            $introHtml,
            $this->escape($this->t($languageCode, 'invoice_number')),
            $this->escape($this->t($languageCode, 'invoice_date')),
            $this->escape($this->t($languageCode, 'original_due')),
            $this->escape($this->t($languageCode, 'open_amount')),
            $referenceRows,
            $feeLine,
            $this->escape($this->t($languageCode, 'amount_due')),
            $this->formatMoney($amountDue, $company, $languageCode),
            $deadlineLine,
            $noteHtml,
            $closingBlock
        );
    }

    private function customIntro(?Texts $texts, int $level): ?string {
        return match ($level) {
            1 => $texts?->getDunningText1(),
            2 => $texts?->getDunningText2(),
            3 => $texts?->getDunningText3(),
            default => null,
        };
    }

    private function renderPdf(string $html): string {
        if (!class_exists(Dompdf::class)) {
            throw new RuntimeException('PDF-Engine nicht installiert (dompdf).');
        }

        $options = new Options();
        $options->set('isRemoteEnabled', true);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'Helvetica');
        $options->set('chroot', [sys_get_temp_dir(), realpath(getcwd())]);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    private function escape(?string $value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function t(string $languageCode, string $key): string {
        return $this->documentLocaleService->t($languageCode, $key);
    }

    private function formatMoney(?int $cents, ?Company $company, string $languageCode): string {
        return $this->documentLocaleService->formatMoney($cents, $company?->getCurrencyCode(), $languageCode);
    }

    private function sanitizeFilenamePart(string $value): string {
        $clean = preg_replace('/[^a-zA-Z0-9._-]+/', '_', trim($value)) ?: 'document';
        return trim($clean, '._-') ?: 'document';
    }

    private function loadCustomer(?int $customerId, int $companyId): ?Customer {
        if (!$customerId) {
            return null;
        }
        try {
            /** @var Customer $customer */
            $customer = $this->customerMapper->findByIdAndCompanyId($customerId, $companyId);
            return $customer;
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return null;
        }
    }

    private function loadCompany(int $companyId): ?Company {
        try {
            /** @var Company $company */
            $company = $this->companyMapper->find($companyId);
            return $company;
        } catch (DoesNotExistException | MultipleObjectsReturnedException $e) {
            return null;
        }
    }

    private function loadTexts(int $companyId): ?Texts {
        $items = $this->textsMapper->findAllByCompanyId($companyId, 1, 0);
        return $items[0] ?? null;
    }

    private function loadMisc(int $companyId): ?MiscSetting {
        $items = $this->miscSettingMapper->findAllByCompanyId($companyId, 1, 0);
        return $items[0] ?? null;
    }

    /**
     * @return array{0: string, 1: string} [size, html]
     */
    private function buildLogoBlock(?Company $company): array {
        $size = $this->normalizeLogoSize($company?->getLogoSize());
        $data = trim((string)($company?->getLogoData() ?? ''));
        $mime = trim((string)($company?->getLogoMime() ?? ''));
        if ($data === '' || $mime === '' || !str_starts_with($mime, 'image/')) {
            return [$size, ''];
        }
        $bytes = base64_decode($data, true);
        if ($bytes === false || $bytes === '') {
            return [$size, ''];
        }
        $ext = match ($mime) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            default => 'png',
        };
        $companyId = (int)($company->getId() ?? 0);
        $hash = substr(md5($data), 0, 10);
        $path = sprintf('%s/nextledger-logo-%d-%s.%s', sys_get_temp_dir(), $companyId, $hash, $ext);
        if (!file_exists($path) || filesize($path) !== strlen($bytes)) {
            @file_put_contents($path, $bytes);
        }
        if (!file_exists($path)) {
            return [$size, ''];
        }
        $heightPx = match ($size) {
            'small' => 32,
            'large' => 110,
            default => 64,
        };
        $cssClass = match ($size) {
            'small' => 'logo-small',
            'large' => 'logo-large',
            default => 'logo-medium',
        };
        $html = sprintf(
            '<img class="%s" height="%d" src="%s" alt="logo">',
            $cssClass,
            $heightPx,
            $this->escape($path)
        );
        return [$size, $html];
    }

    /**
     * @return array{showVatId: bool, showTaxId: bool, showPhone: bool, showEmail: bool, companyBlockPosition: string, fontSize: string}
     */
    private function getDocLayout(?Company $company): array {
        $defaults = [
            'showVatId' => false,
            'showTaxId' => false,
            'showPhone' => false,
            'showEmail' => true,
            'companyBlockPosition' => 'right',
            'fontSize' => 'normal',
        ];
        $raw = trim((string)($company?->getDocLayout() ?? ''));
        if ($raw === '') {
            return $defaults;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $defaults;
        }
        $layout = array_merge($defaults, array_intersect_key($decoded, $defaults));
        $layout['companyBlockPosition'] = in_array($layout['companyBlockPosition'], ['left', 'right'], true)
            ? $layout['companyBlockPosition'] : 'right';
        $layout['fontSize'] = in_array($layout['fontSize'], ['small', 'normal', 'large'], true)
            ? $layout['fontSize'] : 'normal';
        foreach (['showVatId', 'showTaxId', 'showPhone', 'showEmail'] as $flag) {
            $layout[$flag] = (bool)$layout[$flag];
        }
        return $layout;
    }

    private function resolveFontSize(array $layout): int {
        return match ($layout['fontSize']) {
            'small' => 11,
            'large' => 13,
            default => 12,
        };
    }

    private function buildCompanyBlock(?Company $company, array $layout): string {
        if ($company === null) {
            return '';
        }
        $lines = [
            $this->escape($company->getName()),
            trim($this->escape($company->getStreet()) . ' ' . $this->escape($company->getHouseNumber())),
            trim($this->escape($company->getZip()) . ' ' . $this->escape($company->getCity())),
        ];
        if ($layout['showEmail'] && $company->getEmail()) {
            $lines[] = $this->escape($company->getEmail());
        }
        if ($layout['showPhone'] && $company->getPhone()) {
            $lines[] = $this->escape($company->getPhone());
        }
        if ($layout['showVatId'] && $company->getVatId()) {
            $lines[] = 'USt-IdNr.: ' . $this->escape($company->getVatId());
        }
        if ($layout['showTaxId'] && $company->getTaxId()) {
            $lines[] = 'St.-Nr.: ' . $this->escape($company->getTaxId());
        }
        return implode('<br>', array_filter($lines, static fn(string $line): bool => $line !== ''));
    }

    private function buildCompanyHeader(string $size, string $logoHtml, string $companyBlock, array $layout = []): string {
        $position = $layout['companyBlockPosition'] ?? 'right';
        $align = $position === 'left' ? 'left' : 'right';
        $companyDiv = sprintf('<div class="company" style="text-align:%s">%s</div>', $align, $companyBlock);
        if ($logoHtml === '') {
            return $companyDiv;
        }
        if ($size === 'large') {
            return sprintf('<div class="logo-banner">%s</div>%s', $logoHtml, $companyDiv);
        }
        $logoWidth = $size === 'small' ? 55 : 45;
        $companyWidth = 100 - $logoWidth;
        if ($position === 'left') {
            return sprintf(
                '<table class="header"><tr>'
                . '<td class="company" style="width:%d%%; text-align:left">%s</td>'
                . '<td style="width:%d%%; text-align:right">%s</td>'
                . '</tr></table>',
                $companyWidth,
                $companyBlock,
                $logoWidth,
                $logoHtml
            );
        }
        return sprintf(
            '<table class="header"><tr>'
            . '<td style="width:%d%%; text-align:left">%s</td>'
            . '<td class="company" style="width:%d%%; text-align:right">%s</td>'
            . '</tr></table>',
            $logoWidth,
            $logoHtml,
            $companyWidth,
            $companyBlock
        );
    }

    private function normalizeLogoSize(?string $value): string {
        $allowed = ['small', 'medium', 'large'];
        $normalized = strtolower(trim((string)($value ?? '')));
        return in_array($normalized, $allowed, true) ? $normalized : 'medium';
    }
}
