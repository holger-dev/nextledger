import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const base = '/apps/nextledger/api'

export const getDunningSummary = () =>
  axios.get(generateUrl(`${base}/dunnings/summary`)).then((r) => r.data)

export const getDunnings = (invoiceId) =>
  axios.get(generateUrl(`${base}/invoices/${invoiceId}/dunnings`)).then((r) => r.data)

export const createDunning = (invoiceId, payload) =>
  axios.post(generateUrl(`${base}/invoices/${invoiceId}/dunnings`), payload).then((r) => r.data)

export const deleteDunning = (id) =>
  axios.delete(generateUrl(`${base}/dunnings/${id}`)).then((r) => r.data)

export const getDunningPdfUrl = (id) =>
  generateUrl(`${base}/dunnings/${id}/pdf`)

export const sendDunningEmail = (id, payload) =>
  axios.post(generateUrl(`${base}/dunnings/${id}/send-email`), payload).then((r) => r.data)
