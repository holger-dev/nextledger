<template>
  <section class="invoices">
    <div class="header">
      <div>
        <h1>{{ t('title') }}</h1>
        <p class="subline">{{ t('subline') }}</p>
      </div>
      <NcButton type="primary" @click="openCreateView">{{ t('newInvoice') }}</NcButton>
    </div>

    <NcLoadingIcon v-if="loading" />

    <div v-else class="content">
      <div class="filters">
        <div class="filter-group">
          <NcSelect
            id="invoiceCustomerFilter"
            v-model="filterCustomerId"
            :options="customerFilterOptions"
            :reduce="(option) => option.value"
            :append-to-body="false"
            :clearable="true"
            :input-label="t('customer')"
            :label-outside="true"
            :placeholder="t('allCustomers')"
          />
        </div>
        <div class="filter-group">
          <NcTextField
            :label="t('dateFrom')"
            type="text"
            placeholder="YYYY-MM-DD"
            :value.sync="filterDateFrom"
          />
        </div>
        <div class="filter-group">
          <NcTextField
            :label="t('dateTo')"
            type="text"
            placeholder="YYYY-MM-DD"
            :value.sync="filterDateTo"
          />
        </div>
        <div class="filter-group">
          <NcSelect
            id="invoiceSort"
            v-model="sortBy"
            :options="sortOptions"
            :reduce="(option) => option.value"
            :append-to-body="false"
            :clearable="false"
            :input-label="t('sorting')"
            :label-outside="true"
          />
        </div>
        <div class="filter-group filter-group--switch">
          <NcCheckboxRadioSwitch :checked.sync="filterOverdueOnly" type="switch">
            {{ t('overdueOnly') }}
          </NcCheckboxRadioSwitch>
        </div>
      </div>

      <NcEmptyContent
        v-if="filteredInvoices.length === 0"
        :name="t('emptyName')"
        :description="t('emptyDescription')"
      />

      <table v-else class="table">
        <thead>
          <tr>
            <th>{{ t('number') }}</th>
            <th>{{ t('customer') }}</th>
            <th>{{ t('case') }}</th>
            <th>{{ t('date') }}</th>
            <th class="price">{{ t('total') }}</th>
            <th>{{ t('status') }}</th>
            <th class="actions">{{ t('actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="invoice in filteredInvoices">
            <tr :key="invoice.id">
              <td class="name">
                <button class="link" type="button" @click="toggleExpand(invoice)">
                  {{ invoice.number || '–' }}
                </button>
              </td>
              <td>{{ customerName(invoice.customerId) }}</td>
              <td>{{ caseName(invoice.caseId) }}</td>
              <td>{{ formatDate(invoice.issueDate) }}</td>
              <td class="price">{{ formatPrice(invoice.totalCents) }}</td>
              <td>
                <span v-if="isOverdue(invoice)" class="badge badge--overdue">
                  {{ t('overdue') }} ({{ overdueDays(invoice) }}&nbsp;{{ overdueDays(invoice) === 1 ? t('overdueDay') : t('overdueDays') }})
                </span>
                <span v-else>{{ statusLabel(invoice.status) }}</span>
                <span v-if="dunningLevelOf(invoice)" class="badge badge--dunning">
                  {{ dunningLevelShort(dunningLevelOf(invoice)) }}
                </span>
              </td>
              <td class="actions">
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('editInvoice')"
                  :title="t('edit')"
                  @click="openEditInvoice(invoice)"
                >
                  <template #icon>
                    <Pencil :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('sendInvoice')"
                  :title="t('send')"
                  @click="openSendInvoiceModal(invoice)"
                >
                  <template #icon>
                    <EmailOutline :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('downloadPdf')"
                  :title="t('downloadPdf')"
                  @click="downloadPdf(invoice)"
                >
                  <template #icon>
                    <DownloadBoxOutline :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('downloadZugferdXml')"
                  :title="t('downloadZugferdXml')"
                  @click="downloadZugferdXml(invoice)"
                >
                  <template #icon>
                    <CodeJson :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  v-if="invoice.status !== 'paid'"
                  type="tertiary-no-background"
                  :aria-label="t('dunningAction')"
                  :title="t('dunningAction')"
                  @click="openDunningModal(invoice)"
                >
                  <template #icon>
                    <BellRingOutline :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('markInvoicePaid')"
                  :title="t('markAsPaid')"
                  :disabled="invoice.status === 'paid'"
                  @click="markPaid(invoice)"
                >
                  <template #icon>
                    <CheckCircleOutline :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('deleteInvoice')"
                  :title="t('delete')"
                  @click="removeInvoice(invoice)"
                >
                  <template #icon>
                    <TrashCanOutline :size="18" />
                  </template>
                </NcButton>
              </td>
            </tr>
            <tr v-if="expandedId === invoice.id" :key="`detail-${invoice.id}`">
              <td colspan="7" class="detail">
                <div class="detail-inner">
                  <h3>{{ t('positions') }}</h3>
                  <NcEmptyContent
                    v-if="invoiceItems.length === 0"
                    :name="t('noPositions')"
                    :description="t('noPositionsInvoiceDescription')"
                  />
                  <table v-else class="table compact">
                    <thead>
                      <tr>
                        <th>{{ t('position') }}</th>
                        <th>{{ t('description') }}</th>
                        <th class="price">{{ t('quantity') }}</th>
                        <th class="price">{{ t('unit') }}</th>
                        <th class="price">{{ t('total') }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="item in invoiceItems" :key="item.id">
                        <td class="name">{{ item.name || '–' }}</td>
                        <td>{{ item.description || '–' }}</td>
                        <td class="price">{{ item.quantity || '–' }}</td>
                        <td class="price">{{ formatPrice(item.unitPriceCents) }}</td>
                        <td class="price">{{ formatPrice(item.totalCents) }}</td>
                      </tr>
                    </tbody>
                  </table>
                  <p v-if="itemsError" class="error">{{ itemsError }}</p>
                </div>
              </td>
            </tr>
          </template>
        </tbody>
      </table>

      <p v-if="error" class="error">{{ error }}</p>
    </div>

    <NcModal v-if="showSendInvoiceModal" size="normal" @close="closeSendInvoiceModal">
      <div class="modal__content">
        <h2>{{ t('sendInvoiceModalTitle') }}</h2>
        <template v-if="isDirectEmail">
          <p>{{ directDeliveryHint }}</p>
          <div class="email-preview">
            <NcTextField
              :label="t('recipient')"
              :value.sync="sendInvoiceRecipients"
              :label-outside="true"
              :placeholder="t('recipientPlaceholder')"
            />
            <p v-if="!parsedRecipients.length" class="error">
              {{ t('noRecipientHint') }}
            </p>
            <p v-if="effectiveFromEmail"><strong>{{ t('sender') }}:</strong> {{ effectiveFromEmail }}</p>
            <p v-if="effectiveReplyToEmail"><strong>{{ t('replyTo') }}:</strong> {{ effectiveReplyToEmail }}</p>
            <NcTextField
              :label="t('subject')"
              :value.sync="sendInvoiceSubject"
              :label-outside="true"
            />
            <p><strong>{{ t('attachment') }}:</strong> {{ sendInvoicePreview?.attachmentName || '–' }}</p>
            <label class="email-body-label">{{ t('emailBody') }}</label>
            <textarea
              v-model="sendInvoiceBody"
              class="email-body-input"
              rows="10"
            ></textarea>
            <p class="hint">{{ t('editHint') }}</p>
          </div>
          <div class="actions">
            <NcButton
              type="primary"
              :disabled="!canSendInvoiceEmail || sendingInvoice"
              @click="sendInvoiceDirect"
            >
              {{ t('sendEmail') }}
            </NcButton>
            <NcButton type="secondary" @click="closeSendInvoiceModal">{{ t('cancel') }}</NcButton>
            <span v-if="sendingInvoice" class="hint">{{ t('sending') }}</span>
            <span v-if="sentInvoiceEmail" class="success">{{ t('sent') }}</span>
            <span v-if="sendInvoiceError" class="error">{{ sendInvoiceError }}</span>
          </div>
        </template>
        <template v-else>
          <p>
            {{ t('pdfDownloadedHint') }}
          </p>
          <p>
            {{ t('templateOpensHint') }}
          </p>
          <div class="actions">
            <NcButton
              type="primary"
              :disabled="!canSendInvoiceEmail"
              @click="openInvoiceMailto"
            >
              {{ t('createMailTemplate') }}
            </NcButton>
            <NcButton type="secondary" @click="closeSendInvoiceModal">{{ t('close') }}</NcButton>
          </div>
          <p class="hint">
            {{ t('manualAttachmentHint') }}
          </p>
        </template>
      </div>
    </NcModal>

    <NcModal v-if="showDunningModal" size="normal" @close="closeDunningModal">
      <div class="modal__content">
        <h2>{{ t('dunningModalTitle') }} – {{ dunningTarget?.number || '–' }}</h2>
        <p class="hint">
          {{ t('total') }}: {{ formatPrice(dunningTarget?.totalCents) }}
          <template v-if="dunningTarget?.dueDate">
            · {{ t('dueOn') }}: {{ formatDate(dunningTarget.dueDate) }}
          </template>
        </p>

        <h3>{{ t('dunningExisting') }}</h3>
        <NcLoadingIcon v-if="loadingDunnings" />
        <p v-else-if="dunnings.length === 0" class="hint">{{ t('dunningNone') }}</p>
        <table v-else class="table compact">
          <thead>
            <tr>
              <th>{{ t('dunningLevel') }}</th>
              <th>{{ t('date') }}</th>
              <th>{{ t('dunningDeadline') }}</th>
              <th class="price">{{ t('dunningFee') }}</th>
              <th class="actions">{{ t('actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="entry in dunnings" :key="entry.id">
              <td>{{ dunningLevelLabel(entry.level) }}</td>
              <td>{{ formatDate(entry.issueDate) }}</td>
              <td>{{ formatDate(entry.deadline) }}</td>
              <td class="price">{{ entry.feeCents ? formatPrice(entry.feeCents) : '–' }}</td>
              <td class="actions">
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('downloadPdf')"
                  :title="t('downloadPdf')"
                  @click="downloadDunningPdf(entry)"
                >
                  <template #icon>
                    <DownloadBoxOutline :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  v-if="isDirectEmail"
                  type="tertiary-no-background"
                  :aria-label="t('dunningSend')"
                  :title="t('dunningSend')"
                  @click="openSendDunningModal(entry)"
                >
                  <template #icon>
                    <EmailOutline :size="18" />
                  </template>
                </NcButton>
                <NcButton
                  type="tertiary-no-background"
                  :aria-label="t('dunningDelete')"
                  :title="t('dunningDelete')"
                  @click="removeDunning(entry)"
                >
                  <template #icon>
                    <TrashCanOutline :size="18" />
                  </template>
                </NcButton>
              </td>
            </tr>
          </tbody>
        </table>

        <template v-if="nextDunningLevel <= 3">
          <h3>{{ t('dunningCreateTitle') }}: {{ dunningLevelLabel(nextDunningLevel) }}</h3>
          <div class="dunning-form">
            <NcTextField
              :label="t('dunningDeadlineLabel')"
              type="text"
              placeholder="YYYY-MM-DD"
              :value.sync="dunningDeadline"
            />
            <NcTextField
              :label="t('dunningFeeLabel')"
              type="text"
              placeholder="0,00"
              :value.sync="dunningFee"
            />
          </div>
          <label class="email-body-label">{{ t('dunningNoteLabel') }}</label>
          <textarea v-model="dunningNote" class="email-body-input" rows="3"></textarea>
          <p class="hint">{{ t('dunningTextHint') }}</p>
          <div class="actions">
            <NcButton type="primary" :disabled="creatingDunning" @click="createDunningNow">
              {{ t('dunningCreate') }}
            </NcButton>
            <NcButton type="secondary" @click="closeDunningModal">{{ t('close') }}</NcButton>
            <span v-if="creatingDunning" class="hint">{{ t('saving') }}</span>
            <span v-if="dunningError" class="error">{{ dunningError }}</span>
          </div>
        </template>
        <template v-else>
          <p class="hint">{{ t('dunningMaxReached') }}</p>
          <div class="actions">
            <NcButton type="secondary" @click="closeDunningModal">{{ t('close') }}</NcButton>
            <span v-if="dunningError" class="error">{{ dunningError }}</span>
          </div>
        </template>
      </div>
    </NcModal>

    <NcModal v-if="showSendDunningModal" size="normal" @close="closeSendDunningModal">
      <div class="modal__content">
        <h2>{{ t('sendDunningModalTitle') }}</h2>
        <p>{{ directDeliveryHint }}</p>
        <div class="email-preview">
          <NcTextField
            :label="t('recipient')"
            :value.sync="sendDunningRecipients"
            :label-outside="true"
            :placeholder="t('recipientPlaceholder')"
          />
          <p v-if="!parsedDunningRecipients.length" class="error">
            {{ t('noRecipientHint') }}
          </p>
          <p v-if="effectiveFromEmail"><strong>{{ t('sender') }}:</strong> {{ effectiveFromEmail }}</p>
          <p v-if="effectiveReplyToEmail"><strong>{{ t('replyTo') }}:</strong> {{ effectiveReplyToEmail }}</p>
          <NcTextField
            :label="t('subject')"
            :value.sync="sendDunningSubject"
            :label-outside="true"
          />
          <label class="email-body-label">{{ t('emailBody') }}</label>
          <textarea
            v-model="sendDunningBody"
            class="email-body-input"
            rows="10"
          ></textarea>
        </div>
        <div class="actions">
          <NcButton
            type="primary"
            :disabled="!parsedDunningRecipients.length || sendingDunning"
            @click="sendDunningDirect"
          >
            {{ t('sendEmail') }}
          </NcButton>
          <NcButton type="secondary" @click="closeSendDunningModal">{{ t('cancel') }}</NcButton>
          <span v-if="sendingDunning" class="hint">{{ t('sending') }}</span>
          <span v-if="sentDunningEmail" class="success">{{ t('sent') }}</span>
          <span v-if="sendDunningError" class="error">{{ sendDunningError }}</span>
        </div>
      </div>
    </NcModal>
  </section>
</template>

<script>
import { NcButton, NcEmptyContent, NcLoadingIcon, NcModal } from '@nextcloud/vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/dist/Components/NcCheckboxRadioSwitch.mjs'
import NcSelect from '@nextcloud/vue/dist/Components/NcSelect.mjs'
import NcTextField from '@nextcloud/vue/dist/Components/NcTextField.mjs'
import BellRingOutline from 'vue-material-design-icons/BellRingOutline.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import CodeJson from 'vue-material-design-icons/CodeJson.vue'
import DownloadBoxOutline from 'vue-material-design-icons/DownloadBoxOutline.vue'
import EmailOutline from 'vue-material-design-icons/EmailOutline.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import {
  deleteInvoice,
  getInvoicePdfUrl,
  getInvoiceZugferdXmlUrl,
  getInvoices,
  sendInvoiceEmail,
  updateInvoice,
} from '../api/invoices'
import { getInvoiceItems } from '../api/invoiceItems'
import {
  createDunning,
  deleteDunning,
  getDunningPdfUrl,
  getDunningSummary,
  getDunnings,
  sendDunningEmail,
} from '../api/dunnings'
import { getCases } from '../api/cases'
import { getCustomers } from '../api/customers'
import { getCompany, getEmailBehavior, getTexts } from '../api/settings'

export default {
  name: 'Invoices',
  components: {
    NcButton,
    NcCheckboxRadioSwitch,
    NcEmptyContent,
    NcLoadingIcon,
    NcModal,
    NcSelect,
    NcTextField,
    BellRingOutline,
    CheckCircleOutline,
    CodeJson,
    DownloadBoxOutline,
    EmailOutline,
    Pencil,
    TrashCanOutline,
  },
  data() {
    return {
      loading: true,
      error: '',
      itemsError: '',
      invoices: [],
      customers: [],
      cases: [],
      texts: null,
      emailBehavior: null,
      company: null,
      expandedId: null,
      invoiceItems: [],
      filterCustomerId: null,
      filterDateFrom: '',
      filterDateTo: '',
      sortBy: 'date_desc',
      showSendInvoiceModal: false,
      sendInvoiceTarget: null,
      sendInvoiceMailto: '',
      sendInvoicePreview: null,
      sendInvoiceRecipients: '',
      sendInvoiceSubject: '',
      sendInvoiceBody: '',
      sendInvoiceError: '',
      sendingInvoice: false,
      sentInvoiceEmail: false,
      filterOverdueOnly: false,
      dunningSummary: {},
      showDunningModal: false,
      dunningTarget: null,
      dunnings: [],
      loadingDunnings: false,
      creatingDunning: false,
      dunningDeadline: '',
      dunningFee: '',
      dunningNote: '',
      dunningError: '',
      showSendDunningModal: false,
      sendDunningTarget: null,
      sendDunningRecipients: '',
      sendDunningSubject: '',
      sendDunningBody: '',
      sendDunningError: '',
      sendingDunning: false,
      sentDunningEmail: false,
    }
  },
  computed: {
    customerMap() {
      return new Map(this.customers.map((customer) => [customer.id, customer]))
    },
    caseMap() {
      return new Map(this.cases.map((item) => [item.id, item]))
    },
    customerFilterOptions() {
      return this.customers.map((customer) => ({
        label: customer.company || this.t('unnamed'),
        value: customer.id,
      }))
    },
    sortOptions() {
      return [
        { label: this.t('sortDateDesc'), value: 'date_desc' },
        { label: this.t('sortDateAsc'), value: 'date_asc' },
        { label: this.t('sortPriceDesc'), value: 'price_desc' },
        { label: this.t('sortPriceAsc'), value: 'price_asc' },
      ]
    },
    filteredInvoices() {
      const from = this.filterDateFrom ? this.dateInputToUnix(this.filterDateFrom) : null
      const to = this.filterDateTo ? this.dateInputToUnix(this.filterDateTo, true) : null

      const filtered = this.invoices.filter((invoice) => {
        if (this.filterCustomerId && invoice.customerId !== this.filterCustomerId) {
          return false
        }
        if (from && (!invoice.issueDate || invoice.issueDate < from)) {
          return false
        }
        if (to && (!invoice.issueDate || invoice.issueDate > to)) {
          return false
        }
        if (this.filterOverdueOnly && !this.isOverdue(invoice)) {
          return false
        }
        return true
      })

      return filtered.sort((a, b) => this.sortInvoices(a, b))
    },
    canSendInvoiceEmail() {
      if (this.isDirectEmail) {
        return this.parsedRecipients.length > 0
      }
      return !!this.sendInvoiceMailto
    },
    parsedRecipients() {
      return (this.sendInvoiceRecipients || '')
        .split(/[,;\s]+/)
        .map((entry) => entry.trim())
        .filter((entry) => /.+@.+\..+/.test(entry))
    },
    isDirectEmail() {
      const mode = this.emailBehavior?.mode
      return mode === 'direct' || mode === 'admin_smtp' || mode === 'nextcloud_mail'
    },
    directDeliveryHint() {
      if (this.emailBehavior?.mode === 'nextcloud_mail') {
        return this.t('directDeliveryMailHint')
      }
      return this.t('directDeliveryAdminHint')
    },
    effectiveFromEmail() {
      return (this.emailBehavior?.effectiveFromEmail || '').trim()
    },
    effectiveReplyToEmail() {
      return (this.emailBehavior?.effectiveReplyToEmail || '').trim()
    },
    nextDunningLevel() {
      const max = this.dunnings.reduce((acc, entry) => Math.max(acc, entry.level || 0), 0)
      return max + 1
    },
    parsedDunningRecipients() {
      return (this.sendDunningRecipients || '')
        .split(/[,;\s]+/)
        .map((entry) => entry.trim())
        .filter((entry) => /.+@.+\..+/.test(entry))
    },
  },
  async mounted() {
    await this.load()
  },
  methods: {
    t(key) {
      return this.$tKey(`invoices.${key}`, key)
    },
    async load() {
      this.loading = true
      this.error = ''
      try {
        const [invoices, customers, cases, texts, emailBehavior, company, dunningSummary] = await Promise.all([
          getInvoices(),
          getCustomers(),
          getCases(),
          getTexts(),
          getEmailBehavior(),
          getCompany().catch(() => null),
          getDunningSummary().catch(() => ({})),
        ])
        this.invoices = Array.isArray(invoices) ? invoices : []
        this.customers = Array.isArray(customers) ? customers : []
        this.cases = Array.isArray(cases) ? cases : []
        this.texts = texts || {}
        this.emailBehavior = emailBehavior || { mode: 'manual' }
        this.company = company || null
        this.dunningSummary = dunningSummary && typeof dunningSummary === 'object' ? dunningSummary : {}
      } catch (e) {
        this.error = this.t('loadError')
      } finally {
        this.loading = false
      }
    },
    openCreateView() {
      this.$router.push({ name: 'invoices-new' })
    },
    openEditInvoice(invoice) {
      this.$router.push({ name: 'invoices-edit', params: { id: invoice.id } })
    },
    async toggleExpand(invoice) {
      if (this.expandedId === invoice.id) {
        this.expandedId = null
        this.invoiceItems = []
        return
      }
      this.expandedId = invoice.id
      await this.loadItems(invoice.id)
    },
    async loadItems(invoiceId) {
      this.itemsError = ''
      try {
        const items = await getInvoiceItems(invoiceId)
        this.invoiceItems = Array.isArray(items) ? items : []
      } catch (e) {
        this.invoiceItems = []
        this.itemsError = this.t('itemsLoadError')
      }
    },
    async removeInvoice(invoice) {
      if (!window.confirm(this.t('deleteConfirm'))) {
        return
      }
      try {
        await deleteInvoice(invoice.id)
        this.invoices = this.invoices.filter((item) => item.id !== invoice.id)
        if (this.expandedId === invoice.id) {
          this.expandedId = null
          this.invoiceItems = []
        }
      } catch (e) {
        this.error = this.t('deleteError')
      }
    },
    async markPaid(invoice) {
      if (invoice.status === 'paid') {
        return
      }
      try {
        const payload = this.buildUpdatePayload(invoice, 'paid')
        await updateInvoice(invoice.id, payload)
        this.invoices = this.invoices.map((item) =>
          item.id === invoice.id ? { ...item, status: 'paid' } : item
        )
      } catch (e) {
        this.error = this.t('statusUpdateError')
      }
    },
    buildUpdatePayload(invoice, status) {
      return {
        number: invoice.number || null,
        status,
        caseId: invoice.caseId,
        customerId: invoice.customerId,
        invoiceType: invoice.invoiceType || 'standard',
        relatedOfferId: invoice.relatedOfferId || null,
        servicePeriodStart: invoice.servicePeriodStart || null,
        servicePeriodEnd: invoice.servicePeriodEnd || null,
        issueDate: invoice.issueDate,
        dueDate: invoice.dueDate,
        greetingText: invoice.greetingText || null,
        extraText: invoice.extraText || null,
        footerText: invoice.footerText || null,
        subtotalCents: invoice.subtotalCents,
        taxCents: invoice.taxCents,
        totalCents: invoice.totalCents,
        taxRateBp: invoice.taxRateBp,
        isSmallBusiness: invoice.isSmallBusiness,
      }
    },
    downloadPdf(invoice) {
      const url = getInvoicePdfUrl(invoice.id)
      window.open(url, '_blank')
    },
    downloadZugferdXml(invoice) {
      const url = getInvoiceZugferdXmlUrl(invoice.id)
      window.open(url, '_blank')
    },
    openSendInvoiceModal(invoice) {
      this.sendInvoiceTarget = invoice
      this.sendInvoiceError = ''
      this.sentInvoiceEmail = false
      const emailData = this.buildInvoiceEmailData(invoice)
      this.sendInvoicePreview = {
        ...emailData,
        attachmentName: this.buildInvoiceAttachmentName(invoice),
      }
      // Issue #13: preview values are editable per email — prefill from templates
      this.sendInvoiceRecipients = (emailData.to || []).join(', ')
      this.sendInvoiceSubject = emailData.subject || ''
      this.sendInvoiceBody = emailData.body || ''
      this.sendInvoiceMailto = this.buildInvoiceMailtoFromData(emailData)
      if (!this.isDirectEmail) {
        const pdfUrl = getInvoicePdfUrl(invoice.id)
        window.open(pdfUrl, '_blank')
      }
      this.showSendInvoiceModal = true
    },
    closeSendInvoiceModal() {
      this.showSendInvoiceModal = false
      this.sendInvoiceTarget = null
      this.sendInvoiceMailto = ''
      this.sendInvoicePreview = null
      this.sendInvoiceRecipients = ''
      this.sendInvoiceSubject = ''
      this.sendInvoiceBody = ''
      this.sendInvoiceError = ''
      this.sendingInvoice = false
      this.sentInvoiceEmail = false
    },
    openInvoiceMailto() {
      // rebuild from the (possibly edited) preview values
      const mailto = this.buildInvoiceMailtoFromData({
        to: this.parsedRecipients,
        subject: this.sendInvoiceSubject,
        body: this.sendInvoiceBody,
      })
      if (!mailto) {
        return
      }
      window.location.href = mailto
    },
    buildInvoiceMailtoFromData(data) {
      const to = data.to.join(',')
      const subject = encodeURIComponent(data.subject)
      const body = encodeURIComponent(data.body)
      const base = to ? `mailto:${to}` : 'mailto:'
      return `${base}?subject=${subject}&body=${body}`
    },
    buildInvoiceEmailData(invoice) {
      const customer = this.customers.find((entry) => entry.id === invoice.customerId)
      const caseItem = this.cases.find((entry) => entry.id === invoice.caseId)
      const contact = (customer?.contactName || '').trim()
      const salutation = contact
        ? this.t('salutationContact').replace('{name}', contact)
        : this.t('salutationDefault')
      const context = {
        invoiceNumber: invoice.number || '',
        customerName: customer?.company || '',
        customerContact: contact,
        customerSalutation: salutation,
        caseName: caseItem?.name || '',
        total: this.formatPrice(invoice.totalCents),
        issueDate: invoice.issueDate
          ? new Date(invoice.issueDate * 1000).toLocaleDateString('de-DE')
          : '',
      }

      const subjectTemplate = this.texts?.invoiceEmailSubject || this.t('defaultEmailSubject')
      const bodyTemplate =
        this.texts?.invoiceEmailBody ||
        this.t('defaultEmailBody')

      const recipients = this.buildInvoiceRecipients(caseItem, customer)
      return {
        to: recipients,
        subject: this.applyTemplate(subjectTemplate, context),
        body: this.applyTemplate(bodyTemplate, context),
      }
    },
    buildInvoiceAttachmentName(invoice) {
      // Returns a comma-separated list of attachment filenames matching the
      // active company's mailAttachment setting (pdf | xml | both).
      const suffix = invoice.number || invoice.id
      const mode = (this.company?.mailAttachment || 'pdf').toLowerCase()
      const files = []
      if (mode === 'pdf' || mode === 'both') {
        files.push(`Rechnung-${suffix}.pdf`)
      }
      if (mode === 'xml' || mode === 'both') {
        files.push(`Rechnung-${suffix}-zugferd.xml`)
      }
      return files.join(', ')
    },
    async sendInvoiceDirect() {
      if (!this.sendInvoiceTarget || !this.sendInvoicePreview) {
        return
      }
      this.sendingInvoice = true
      this.sendInvoiceError = ''
      this.sentInvoiceEmail = false
      try {
        await sendInvoiceEmail(this.sendInvoiceTarget.id, {
          to: this.parsedRecipients,
          subject: this.sendInvoiceSubject,
          body: this.sendInvoiceBody,
        })
        this.sentInvoiceEmail = true
        window.setTimeout(() => {
          this.closeSendInvoiceModal()
        }, 700)
      } catch (e) {
        // show the backend/SMTP error detail when available (e.g. gateway rejections)
        this.sendInvoiceError = e?.response?.data?.message || this.t('sendError')
      } finally {
        this.sendingInvoice = false
      }
    },
    buildInvoiceRecipients(caseItem, customer) {
      const billingEmail = (customer?.billingEmail || '').trim()
      const contactEmail = (customer?.email || '').trim()
      const recipientState = this.getInvoiceRecipientFlags(customer)
      const recipients = []
      if (recipientState.sendInvoiceToBillingEmail && billingEmail) {
        recipients.push(billingEmail)
      }
      if (recipientState.sendInvoiceToContactEmail && contactEmail) {
        recipients.push(contactEmail)
      }
      return recipients
    },
    getInvoiceRecipientFlags(customer) {
      if (
        customer &&
        ((customer.sendInvoiceToBillingEmail !== null &&
          customer.sendInvoiceToBillingEmail !== undefined) ||
          (customer.sendInvoiceToContactEmail !== null &&
            customer.sendInvoiceToContactEmail !== undefined))
      ) {
        return {
          sendInvoiceToBillingEmail: !!customer.sendInvoiceToBillingEmail,
          sendInvoiceToContactEmail: !!customer.sendInvoiceToContactEmail,
        }
      }
      return this.getInvoiceRecipientDefaults(customer)
    },
    getInvoiceRecipientDefaults(customer) {
      const billingEmail = (customer?.billingEmail || '').trim()
      return {
        sendInvoiceToBillingEmail: !!billingEmail,
        sendInvoiceToContactEmail: !billingEmail,
      }
    },
    applyTemplate(template, context) {
      return Object.entries(context).reduce(
        (text, [key, value]) => text.replaceAll(`{{${key}}}`, value || ''),
        template || ''
      )
    },
    sortInvoices(a, b) {
      switch (this.sortBy) {
        case 'date_asc':
          return (a.issueDate || 0) - (b.issueDate || 0)
        case 'price_desc':
          return (b.totalCents || 0) - (a.totalCents || 0)
        case 'price_asc':
          return (a.totalCents || 0) - (b.totalCents || 0)
        case 'date_desc':
        default:
          return (b.issueDate || 0) - (a.issueDate || 0)
      }
    },
    dateInputToUnix(value, endOfDay = false) {
      if (!value) {
        return null
      }
      const date = new Date(`${value}T00:00:00`)
      if (endOfDay) {
        date.setHours(23, 59, 59, 999)
      }
      return Math.floor(date.getTime() / 1000)
    },
    formatDate(value) {
      if (!value) {
        return '–'
      }
      const date = new Date(value * 1000)
      return date.toLocaleDateString('de-DE')
    },
    formatPrice(value) {
      return this.$formatCurrencyCents(value)
    },
    statusLabel(status) {
      if (status === 'paid') {
        return this.t('paid')
      }
      if (status === 'open') {
        return this.t('open')
      }
      return status || '–'
    },
    customerName(id) {
      return this.customerMap.get(id)?.company || '–'
    },
    isOverdue(invoice) {
      return this.overdueDays(invoice) > 0
    },
    // Full calendar days past the due date; the due date itself is still in time.
    overdueDays(invoice) {
      if (!invoice || invoice.status === 'paid' || !invoice.dueDate) {
        return 0
      }
      const due = new Date(invoice.dueDate * 1000)
      const now = new Date()
      const dueDay = Date.UTC(due.getFullYear(), due.getMonth(), due.getDate())
      const today = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate())
      return Math.max(0, Math.round((today - dueDay) / 86400000))
    },
    dunningLevelOf(invoice) {
      return this.dunningSummary?.[invoice.id]?.maxLevel || 0
    },
    dunningLevelLabel(level) {
      switch (level) {
        case 1:
          return this.t('dunningLevel1')
        case 2:
          return this.t('dunningLevel2')
        case 3:
          return this.t('dunningLevel3')
        default:
          return `${level}`
      }
    },
    dunningLevelShort(level) {
      switch (level) {
        case 1:
          return this.t('dunningLevel1Short')
        case 2:
          return this.t('dunningLevel2Short')
        case 3:
          return this.t('dunningLevel3Short')
        default:
          return `${level}`
      }
    },
    async openDunningModal(invoice) {
      this.dunningTarget = invoice
      this.dunningError = ''
      this.dunningNote = ''
      this.dunningFee = ''
      this.dunningDeadline = this.defaultDunningDeadline()
      this.dunnings = []
      this.showDunningModal = true
      await this.loadDunnings(invoice.id)
    },
    closeDunningModal() {
      this.showDunningModal = false
      this.dunningTarget = null
      this.dunnings = []
      this.dunningError = ''
      this.creatingDunning = false
    },
    defaultDunningDeadline() {
      const date = new Date()
      date.setDate(date.getDate() + 14)
      const month = `${date.getMonth() + 1}`.padStart(2, '0')
      const day = `${date.getDate()}`.padStart(2, '0')
      return `${date.getFullYear()}-${month}-${day}`
    },
    async loadDunnings(invoiceId) {
      this.loadingDunnings = true
      try {
        const items = await getDunnings(invoiceId)
        this.dunnings = Array.isArray(items) ? items : []
      } catch (e) {
        this.dunnings = []
        this.dunningError = this.t('dunningLoadError')
      } finally {
        this.loadingDunnings = false
      }
    },
    // Returns null for an empty field and NaN for invalid input.
    parseFeeCents(value) {
      const raw = String(value || '').replace(/[\s€]/g, '')
      if (raw === '') {
        return null
      }
      const normalized = raw.includes(',')
        ? raw.replace(/\./g, '').replace(',', '.')
        : raw
      return /^\d+(\.\d{1,2})?$/.test(normalized)
        ? Math.round(Number(normalized) * 100)
        : NaN
    },
    // Stored as UTC midnight, like invoice dates, so PDFs show the same day.
    // Returns null for an empty field and NaN for invalid input.
    parseDeadline(value) {
      const raw = String(value || '').trim()
      if (raw === '') {
        return null
      }
      const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(raw)
      if (!match) {
        return NaN
      }
      const time = Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
      return new Date(time).toISOString().slice(0, 10) === raw ? time / 1000 : NaN
    },
    async createDunningNow() {
      if (!this.dunningTarget) {
        return
      }
      const deadline = this.parseDeadline(this.dunningDeadline)
      const feeCents = this.parseFeeCents(this.dunningFee)
      if (Number.isNaN(deadline) || Number.isNaN(feeCents)) {
        this.dunningError = this.t(Number.isNaN(deadline) ? 'dunningDeadlineInvalid' : 'dunningFeeInvalid')
        return
      }
      this.creatingDunning = true
      this.dunningError = ''
      try {
        await createDunning(this.dunningTarget.id, {
          deadline,
          feeCents,
          note: this.dunningNote || null,
        })
        this.dunningNote = ''
        this.dunningFee = ''
        await this.loadDunnings(this.dunningTarget.id)
        await this.refreshDunningSummary()
      } catch (e) {
        this.dunningError = e?.response?.data?.message || this.t('dunningCreateError')
      } finally {
        this.creatingDunning = false
      }
    },
    async removeDunning(entry) {
      if (!window.confirm(this.t('dunningDeleteConfirm'))) {
        return
      }
      try {
        await deleteDunning(entry.id)
        this.dunnings = this.dunnings.filter((item) => item.id !== entry.id)
        await this.refreshDunningSummary()
      } catch (e) {
        this.dunningError = this.t('dunningDeleteError')
      }
    },
    async refreshDunningSummary() {
      try {
        const summary = await getDunningSummary()
        this.dunningSummary = summary && typeof summary === 'object' ? summary : {}
      } catch (e) {
        // badge refresh is non-critical
      }
    },
    downloadDunningPdf(entry) {
      window.open(getDunningPdfUrl(entry.id), '_blank')
    },
    openSendDunningModal(entry) {
      if (!this.dunningTarget) {
        return
      }
      this.sendDunningTarget = entry
      this.sendDunningError = ''
      this.sentDunningEmail = false
      const emailData = this.buildDunningEmailData(this.dunningTarget, entry)
      this.sendDunningRecipients = (emailData.to || []).join(', ')
      this.sendDunningSubject = emailData.subject || ''
      this.sendDunningBody = emailData.body || ''
      this.showSendDunningModal = true
    },
    closeSendDunningModal() {
      this.showSendDunningModal = false
      this.sendDunningTarget = null
      this.sendDunningRecipients = ''
      this.sendDunningSubject = ''
      this.sendDunningBody = ''
      this.sendDunningError = ''
      this.sendingDunning = false
      this.sentDunningEmail = false
    },
    buildDunningEmailData(invoice, dunning) {
      const customer = this.customers.find((entry) => entry.id === invoice.customerId)
      const caseItem = this.cases.find((entry) => entry.id === invoice.caseId)
      const contact = (customer?.contactName || '').trim()
      const salutation = contact
        ? this.t('salutationContact').replace('{name}', contact)
        : this.t('salutationDefault')
      const feeCents = dunning.feeCents || 0
      const context = {
        invoiceNumber: invoice.number || '',
        dunningLevel: this.dunningLevelLabel(dunning.level),
        customerName: customer?.company || '',
        customerContact: contact,
        customerSalutation: salutation,
        caseName: caseItem?.name || '',
        total: this.formatPrice((invoice.totalCents || 0) + feeCents),
        deadline: dunning.deadline
          ? new Date(dunning.deadline * 1000).toLocaleDateString('de-DE')
          : '',
        issueDate: invoice.issueDate
          ? new Date(invoice.issueDate * 1000).toLocaleDateString('de-DE')
          : '',
      }

      const subjectTemplate = this.texts?.dunningEmailSubject || this.t('dunningDefaultEmailSubject')
      const bodyTemplate = this.texts?.dunningEmailBody || this.t('dunningDefaultEmailBody')
      const recipients = this.buildInvoiceRecipients(caseItem, customer)
      return {
        to: recipients,
        subject: this.applyTemplate(subjectTemplate, context),
        body: this.applyTemplate(bodyTemplate, context),
      }
    },
    async sendDunningDirect() {
      if (!this.sendDunningTarget) {
        return
      }
      this.sendingDunning = true
      this.sendDunningError = ''
      this.sentDunningEmail = false
      try {
        await sendDunningEmail(this.sendDunningTarget.id, {
          to: this.parsedDunningRecipients,
          subject: this.sendDunningSubject,
          body: this.sendDunningBody,
        })
        this.sentDunningEmail = true
        window.setTimeout(() => {
          this.closeSendDunningModal()
        }, 700)
      } catch (e) {
        this.sendDunningError = e?.response?.data?.message || this.t('sendError')
      } finally {
        this.sendingDunning = false
      }
    },
    caseName(id) {
      const item = this.caseMap.get(id)
      if (!item) {
        return '–'
      }
      if (item.caseNumber) {
        return `${item.caseNumber} – ${item.name || this.t('unnamed')}`
      }
      return item.name || this.t('unnamed')
    },
  },
}
</script>

<style scoped>
.invoices {
  display: flex;
  flex-direction: column;
  gap: 24px;
}

.header {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: 16px;
}

.subline {
  margin: 4px 0 0;
  color: var(--color-text-lighter, #6b7280);
}

.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 16px;
  align-items: flex-end;
  background: var(--color-background-dark, #f3f4f6);
  border: 1px solid var(--color-border, #e5e7eb);
  border-radius: 10px;
  padding: 12px;
}

.filter-group {
  /* NcSelect has a fixed minimum width of 260px */
  min-width: 260px;
  flex: 1 1 260px;
}

.filter-group--switch {
  display: flex;
  align-items: center;
  min-width: 160px;
  flex: 0 1 auto;
}

.badge {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 10px;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
}

.badge--overdue {
  background: rgba(185, 28, 28, 0.12);
  color: var(--color-error-text, #b91c1c);
}

.badge--dunning {
  background: rgba(180, 83, 9, 0.14);
  color: #b45309;
  margin-left: 6px;
}

.dunning-form {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 16px;
}

.dunning-form > * {
  flex: 1 1 200px;
}

.table {
  width: 100%;
  border-collapse: collapse;
}

.table th,
.table td {
  padding: 10px 8px;
  border-bottom: 1px solid var(--color-border, #e5e7eb);
  vertical-align: top;
}

.table.compact th,
.table.compact td {
  padding: 8px 6px;
}

.table th.price,
.table td.price {
  text-align: right;
  white-space: nowrap;
}

.table th.actions,
.table td.actions {
  text-align: right;
  white-space: nowrap;
}

.table td.actions {
  gap: 0;
}

/* room for four icons per row, so the seven actions fit in two rows */
.table:not(.compact) td.actions {
  min-width: 192px;
}

.table td.name {
  font-weight: 600;
}

.link {
  background: none;
  border: none;
  padding: 0;
  color: var(--color-primary, #1a73e8);
  cursor: pointer;
  font-weight: 600;
}

.detail {
  background: var(--color-background-hover, #f9fafb);
}

.detail-inner {
  padding: 12px 8px 16px;
}

.error {
  color: var(--color-error-text, #b91c1c);
}

.actions {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}

.modal__content {
  margin: calc(var(--default-grid-baseline) * 4);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.modal__content .actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
  margin-top: 8px;
}

.email-preview {
  background: var(--color-background-dark, #f3f4f6);
  border: 1px solid var(--color-border, #e5e7eb);
  border-radius: 8px;
  padding: 12px;
  margin: 12px 0;
}

.email-preview p {
  margin: 4px 0;
}

.email-body {
  white-space: pre-wrap;
  background: var(--color-main-background, #ffffff);
  border: 1px solid var(--color-border, #e5e7eb);
  border-radius: 6px;
  padding: 8px;
  margin-top: 8px;
  max-height: 200px;
  overflow: auto;
}

.email-body-label {
  display: block;
  margin-top: 8px;
  font-weight: 600;
}

.email-body-input {
  width: 100%;
  box-sizing: border-box;
  background: var(--color-main-background, #ffffff);
  border: 1px solid var(--color-border, #e5e7eb);
  border-radius: 6px;
  padding: 8px;
  margin-top: 4px;
  font-family: inherit;
  font-size: inherit;
  resize: vertical;
}

.hint {
  color: var(--color-text-lighter, #6b7280);
}

.success {
  color: var(--color-success-text, #2d9a4f);
}

@media (max-width: 900px) {
  .header {
    flex-direction: column;
    align-items: flex-start;
  }

  .filter-group {
    flex: 1 1 100%;
  }
}
</style>
