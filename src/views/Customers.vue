<template>
  <section class="customers">
    <div class="header">
      <div>
        <h1>{{ t('title') }}</h1>
        <p class="subline">{{ t('subline') }}</p>
      </div>
      <NcButton type="primary" @click="openCreateModal">
        {{ t('newCustomer') }}
      </NcButton>
    </div>

    <NcLoadingIcon v-if="loading" />

    <div v-else class="content">
      <div class="filters">
        <div class="filter-group">
          <NcTextField
            :label="t('searchLabel')"
            :placeholder="t('searchPlaceholder')"
            :value.sync="query"
          />
        </div>
      </div>

      <NcEmptyContent
        v-if="filteredItems.length === 0"
        :name="t('emptyName')"
        :description="t('emptyDescription')"
      />

      <table v-else class="table">
        <thead>
          <tr>
            <th>{{ t('company') }}</th>
            <th>{{ t('contact') }}</th>
            <th>{{ t('city') }}</th>
            <th>{{ t('email') }}</th>
            <th class="actions">{{ t('actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in filteredItems" :key="item.id">
            <td class="name">{{ item.company }}</td>
            <td>{{ item.contactName || '–' }}</td>
            <td>{{ formatLocation(item) }}</td>
            <td>{{ item.email || '–' }}</td>
            <td class="actions">
              <NcButton
                type="tertiary-no-background"
                :aria-label="t('editCustomer')"
                :title="t('edit')"
                @click="editItem(item)"
              >
                <template #icon>
                  <Pencil :size="18" />
                </template>
              </NcButton>
              <NcButton
                type="tertiary-no-background"
                :aria-label="t('deleteCustomer')"
                :title="t('delete')"
                @click="removeItem(item)"
              >
                <template #icon>
                  <TrashCanOutline :size="18" />
                </template>
              </NcButton>
            </td>
          </tr>
        </tbody>
      </table>

      <p v-if="error" class="error">{{ error }}</p>
    </div>

    <NcModal v-if="showModal" size="normal" @close="closeModal">
      <div class="modal__content">
        <h2>{{ editingId ? t('editCustomerTitle') : t('newCustomerTitle') }}</h2>

        <div class="form-group">
          <NcTextField :label="t('companyRequired')" :value.sync="form.company" />
          <p v-if="fieldErrors.company" class="field-error">{{ fieldErrors.company }}</p>
        </div>
        <div class="form-group">
          <NcTextField :label="t('contact')" :value.sync="form.contactName" />
        </div>
        <div class="form-group">
          <NcTextField :label="t('street')" :value.sync="form.street" />
        </div>
        <div class="form-group">
          <NcTextField :label="t('houseNumber')" :value.sync="form.houseNumber" />
        </div>
        <div class="form-group">
          <NcTextField :label="t('zip')" :value.sync="form.zip" />
        </div>
        <div class="form-group">
          <NcTextField :label="t('city')" :value.sync="form.city" />
        </div>
        <div class="form-group">
          <NcTextField :label="t('email')" :value.sync="form.email" />
          <p v-if="fieldErrors.email" class="field-error">{{ fieldErrors.email }}</p>
        </div>
        <div class="form-group">
          <NcTextField :label="t('billingEmail')" :value.sync="form.billingEmail" :label-outside="true" />
          <p v-if="fieldErrors.billingEmail" class="field-error">{{ fieldErrors.billingEmail }}</p>
        </div>
        <div class="form-group">
          <NcTextField :label="t('countryCode')" :value.sync="form.countryCode" />
        </div>
        <div class="form-group">
          <NcTextField :label="t('vatId')" :value.sync="form.vatId" />
        </div>
        <div class="form-group">
          <p class="label">{{ t('invoiceRecipientLabel') }}</p>
          <div class="recipient-switches">
            <NcCheckboxRadioSwitch
              type="switch"
              :checked="form.sendInvoiceToBillingEmail"
              @update:checked="updateRecipientFlag('sendInvoiceToBillingEmail', $event)"
            >
              {{ t('billingEmail') }}
            </NcCheckboxRadioSwitch>
            <NcCheckboxRadioSwitch
              type="switch"
              :checked="form.sendInvoiceToContactEmail"
              @update:checked="updateRecipientFlag('sendInvoiceToContactEmail', $event)"
            >
              {{ t('contact') }}
            </NcCheckboxRadioSwitch>
          </div>
          <p class="hint">{{ t('recipientHint') }}</p>
        </div>

        <div class="actions">
          <NcButton type="primary" :disabled="saving || !canSave" @click="save">
            {{ editingId ? t('update') : t('create') }}
          </NcButton>
          <NcButton type="secondary" @click="closeModal">{{ t('cancel') }}</NcButton>
          <span v-if="saving" class="hint">{{ t('saving') }}</span>
          <span v-if="saved" class="success">{{ t('saved') }}</span>
          <span v-if="error" class="error">{{ error }}</span>
        </div>
      </div>
    </NcModal>
  </section>
</template>

<script>
import { NcButton, NcCheckboxRadioSwitch, NcEmptyContent, NcLoadingIcon, NcModal } from '@nextcloud/vue'
import NcTextField from '@nextcloud/vue/dist/Components/NcTextField.mjs'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import TrashCanOutline from 'vue-material-design-icons/TrashCanOutline.vue'
import {
  createCustomer,
  deleteCustomer,
  getCustomers,
  updateCustomer,
} from '../api/customers'

export default {
  name: 'Customers',
  components: {
    NcButton,
    NcCheckboxRadioSwitch,
    NcEmptyContent,
    NcLoadingIcon,
    NcModal,
    NcTextField,
    Pencil,
    TrashCanOutline,
  },
  data() {
    return {
      loading: true,
      saving: false,
      saved: false,
      error: '',
      items: [],
      query: '',
      editingId: null,
      showModal: false,
      form: {
        company: '',
        contactName: '',
        street: '',
        houseNumber: '',
        zip: '',
        city: '',
        email: '',
        billingEmail: '',
        sendInvoiceToBillingEmail: false,
        sendInvoiceToContactEmail: false,
        countryCode: 'DE',
        vatId: '',
      },
      recipientsTouched: false,
      originalRecipientFlags: {
        sendInvoiceToBillingEmail: null,
        sendInvoiceToContactEmail: null,
      },
      fieldErrors: {},
    }
  },
  computed: {
    canSave() {
      return this.form.company.trim() !== ''
    },
    filteredItems() {
      const query = this.query.trim().toLowerCase()
      if (!query) {
        return this.items
      }
      return this.items.filter((item) => {
        const haystack = [
          item.company,
          item.contactName,
          item.street,
          item.houseNumber,
          item.zip,
          item.city,
          item.email,
          item.billingEmail,
        ]
          .filter(Boolean)
          .join(' ')
          .toLowerCase()
        return haystack.includes(query)
      })
    },
  },
  async mounted() {
    await this.load()
  },
  watch: {
    'form.billingEmail'() {
      if (!this.recipientsTouched) {
        this.applyRecipientDefaults()
      }
    },
    'form.email'() {
      if (!this.recipientsTouched) {
        this.applyRecipientDefaults()
      }
    },
  },
  methods: {
    t(key) {
      return this.$tKey(`customers.${key}`, key)
    },
    isValidEmail(value) {
      if (!value) {
        return true
      }
      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)
    },
    updateRecipientFlag(field, value) {
      this.form[field] = value
      this.recipientsTouched = true
    },
    applyRecipientDefaults() {
      const billingEmail = (this.form.billingEmail || '').trim()
      this.form.sendInvoiceToBillingEmail = !!billingEmail
      this.form.sendInvoiceToContactEmail = !billingEmail
    },
    async load() {
      this.loading = true
      this.error = ''
      try {
        const data = await getCustomers()
        this.items = Array.isArray(data) ? data : []
      } catch (e) {
        this.error = this.t('loadError')
      } finally {
        this.loading = false
      }
    },
    resetForm() {
      this.editingId = null
      this.form = {
        company: '',
        contactName: '',
        street: '',
        houseNumber: '',
        zip: '',
        city: '',
        email: '',
        billingEmail: '',
        sendInvoiceToBillingEmail: false,
        sendInvoiceToContactEmail: false,
        countryCode: 'DE',
        vatId: '',
      }
      this.recipientsTouched = false
      this.originalRecipientFlags = {
        sendInvoiceToBillingEmail: null,
        sendInvoiceToContactEmail: null,
      }
      this.fieldErrors = {}
      this.error = ''
    },
    openCreateModal() {
      this.resetForm()
      this.showModal = true
    },
    closeModal() {
      this.showModal = false
      this.resetForm()
    },
    editItem(item) {
      this.editingId = item.id
      this.form = {
        company: item.company || '',
        contactName: item.contactName || '',
        street: item.street || '',
        houseNumber: item.houseNumber || '',
        zip: item.zip || '',
        city: item.city || '',
        email: item.email || '',
        billingEmail: item.billingEmail || '',
        sendInvoiceToBillingEmail: !!item.sendInvoiceToBillingEmail,
        sendInvoiceToContactEmail: !!item.sendInvoiceToContactEmail,
        countryCode: (item.countryCode || 'DE').toUpperCase(),
        vatId: item.vatId || '',
      }
      this.originalRecipientFlags = {
        sendInvoiceToBillingEmail:
          item.sendInvoiceToBillingEmail === undefined ? null : item.sendInvoiceToBillingEmail,
        sendInvoiceToContactEmail:
          item.sendInvoiceToContactEmail === undefined ? null : item.sendInvoiceToContactEmail,
      }
      this.recipientsTouched = false
      this.applyRecipientDefaults()
      this.fieldErrors = {}
      this.error = ''
      this.showModal = true
    },
    clearFieldErrors() {
      this.fieldErrors = {}
    },
    async save() {
      this.clearFieldErrors()
      if (!this.canSave) {
        this.fieldErrors = { company: this.t('companyRequiredError') }
        return
      }
      if (!this.isValidEmail(this.form.email.trim())) {
        this.fieldErrors = { email: this.t('emailError') }
        return
      }
      if (!this.isValidEmail(this.form.billingEmail.trim())) {
        this.fieldErrors = {
          billingEmail: this.t('billingEmailError'),
        }
        return
      }

      this.saving = true
      this.saved = false
      this.error = ''

      const payload = {
        company: this.form.company.trim(),
        contactName: this.form.contactName.trim(),
        street: this.form.street.trim(),
        houseNumber: this.form.houseNumber.trim(),
        zip: this.form.zip.trim(),
        city: this.form.city.trim(),
        email: this.form.email.trim(),
        billingEmail: this.form.billingEmail.trim(),
        countryCode: (this.form.countryCode || 'DE').trim().toUpperCase(),
        vatId: (this.form.vatId || '').trim(),
        sendInvoiceToBillingEmail: this.recipientsTouched
          ? !!this.form.sendInvoiceToBillingEmail
          : this.originalRecipientFlags.sendInvoiceToBillingEmail,
        sendInvoiceToContactEmail: this.recipientsTouched
          ? !!this.form.sendInvoiceToContactEmail
          : this.originalRecipientFlags.sendInvoiceToContactEmail,
      }

      try {
        if (this.editingId) {
          const saved = await updateCustomer(this.editingId, payload)
          this.items = this.items.map((item) =>
            item.id === this.editingId ? saved : item
          )
        } else {
          const saved = await createCustomer(payload)
          this.items = [...this.items, saved]
          this.resetForm()
        }

        this.saved = true
        window.setTimeout(() => {
          this.saved = false
        }, 2000)
        this.closeModal()
      } catch (e) {
        this.error = this.t('saveError')
      } finally {
        this.saving = false
      }
    },
    async removeItem(item) {
      if (!window.confirm(this.t('deleteConfirm'))) {
        return
      }
      this.saving = true
      this.error = ''
      try {
        await deleteCustomer(item.id)
        this.items = this.items.filter((entry) => entry.id !== item.id)
        if (this.editingId === item.id) {
          this.resetForm()
        }
        if (this.showModal) {
          this.closeModal()
        }
      } catch (e) {
        this.error = this.t('deleteError')
      } finally {
        this.saving = false
      }
    },
    formatLocation(item) {
      const parts = [item.zip, item.city].filter(Boolean)
      return parts.length > 0 ? parts.join(' ') : '–'
    },
  },
}
</script>

<style scoped>
.customers {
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
  min-width: 200px;
  flex: 1 1 220px;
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

.table th.actions,
.table td.actions {
  text-align: right;
  white-space: nowrap;
}

.table td.actions > * {
  margin-left: 8px;
}

.table td.name {
  font-weight: 600;
}

.actions {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
}

.hint {
  color: var(--color-text-lighter, #6b7280);
}

.success {
  color: var(--color-success-text, #2d9a4f);
}

.error {
  color: var(--color-error-text, #b91c1c);
}

.field-error {
  color: var(--color-error-text, #b91c1c);
  font-size: 12px;
}

.label {
  font-weight: 600;
}

.recipient-switches {
  display: flex;
  flex-direction: row;
  gap: 12px;
  flex-wrap: wrap;
}

.hint {
  color: var(--color-text-lighter, #6b7280);
  font-size: 12px;
}

.modal__content {
  margin: calc(var(--default-grid-baseline) * 4);
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin: calc(var(--default-grid-baseline) * 2) 0;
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
