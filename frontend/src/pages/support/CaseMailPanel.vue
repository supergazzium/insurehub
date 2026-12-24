<script setup lang="ts">
/**
 * Case mail — request quotations, read replies, forward the PDF.
 *
 * Phase 4 of docs/support-case-spec.md, restyled in-page: the composers are
 * sections inside this panel rather than modal overlays, matching the
 * inline-card pattern used on the agent/policy pages.
 */
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import {
  fetchCaseMail,
  requestQuotes,
  forwardQuote,
  uploadMailAttachment,
  downloadCaseAttachment,
  fetchCaseFiles,
  reattachCaseFile,
  type CaseMailThread,
  type CaseMailAttachment,
  type SupportCaseRow,
  type SupportCaseInsurerRow,
  type ZohoAttachmentRef,
  type CaseFile,
} from '../../api/supportCases'
import { ApiError } from '../../api/client'
import {
  useCarrierContactsStore,
  DEPARTMENT_LABELS,
  type CarrierContactGroup,
  type ContactDepartment,
} from '../../stores/carrierContacts'
import {
  useEmailTemplatesStore,
  renderTemplate,
  TEMPLATE_VARIABLES,
  type EmailTemplate,
} from '../../stores/emailTemplates'
import { inferInsuranceType } from '../../util/insuranceType'

const props = defineProps<{ caseRow: SupportCaseRow }>()
const emit = defineEmits<{ (e: 'case-updated', row: SupportCaseRow): void }>()

const contactsStore = useCarrierContactsStore()
const templatesStore = useEmailTemplatesStore()

const threads = ref<CaseMailThread[]>([])
const loading = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)

async function loadMail(): Promise<void> {
  loading.value = true
  try {
    threads.value = (await fetchCaseMail(props.caseRow.id)).data
    caseFiles.value = (await fetchCaseFiles(props.caseRow.id)).data
  } catch {
    threads.value = []
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await loadMail()
  // Templates + carrier contact groups are DB-backed and shared with the rest
  // of the app. A failure here must not block reading the thread, so the
  // composer degrades to manual entry instead of erroring.
  await Promise.all([
    templatesStore.load().catch(() => undefined),
    contactsStore.load().catch(() => undefined),
  ])
})
watch(() => props.caseRow.id, loadMail)

function errMessage(e: unknown, fallback: string): string {
  if (e instanceof ApiError && e.body?.errors) {
    const first = Object.values(e.body.errors)[0]
    if (Array.isArray(first) && first.length) return first[0]
  }
  return e instanceof Error ? e.message : fallback
}

// ── Ask an insurer ───────────────────────────────────────────────────────
const showAsk = ref(false)
const askInsurer = ref<SupportCaseInsurerRow | null>(null)
const askForm = ref({ to: '', cc: '', subject: '', body: '' })
const askFiles = ref<ZohoAttachmentRef[]>([])
const uploading = ref(false)
const askPanel = ref<HTMLElement | null>(null)
/** Files already on the case, re-attachable without a fresh upload (#5). */
const caseFiles = ref<CaseFile[]>([])
const reattaching = ref<string | null>(null)
/** ISO datetime to schedule the send, or '' to send now (#6). */
const sendAt = ref('')
const showSchedule = ref(false)
/** Progressive disclosure: the composer defaults to recipients + subject +
 *  body. Template, CC, attachments and scheduling are one click away rather
 *  than competing with the message itself. */
const showTemplatePicker = ref(false)
const showCc = ref(false)
const showAttachments = ref(false)
/** Per-carrier recipient config is the rare case — defaults are correct for
 *  nearly every send — so it collapses behind a toggle instead of rendering
 *  seven expanded blocks ahead of the message. */
const showRecipientConfig = ref(false)
const askTemplateId = ref<string>('')
/** Insurers selected for THIS send. Multi-carrier is the point of the desk —
 *  shopping one quotation across several companies. */
const askInsurerIds = ref<Set<string>>(new Set())
/** Contact-group ids ticked PER INSURER (each carrier has its own groups). */
const askGroupIds = ref<Record<string, Set<string>>>({})
/** Free-form extras typed per insurer, kept separate from the groups. */
const askExtraTo = ref<Record<string, string>>({})

/** The case's product name narrows which of a carrier's groups are relevant. */
const caseInsuranceType = computed(() => inferInsuranceType(props.caseRow.productNote))

/** Groups for one carrier, filtered to this case's insurance type. */
function groupsFor(carrierCode: string): CarrierContactGroup[] {
  return contactsStore.resolveGroups(carrierCode, { insuranceType: caseInsuranceType.value })
}

/** The insurers on this case, in the order they were added. */
const selectableInsurers = computed(() => props.caseRow.insurers ?? [])

/** Insurers actually ticked for this send. */
const chosenInsurers = computed(() =>
  selectableInsurers.value.filter((i) => askInsurerIds.value.has(i.id)),
)

/** Variables the templates can interpolate — mirrors TEMPLATE_VARIABLES. */
function caseVariables(): Record<string, string> {
  const c = props.caseRow
  return {
    caseId: c.caseNo,
    clientName: c.customerName,
    agentName: c.agentName ?? '',
    agentCode: c.agentCode ?? '',
    // In multi-send the body is rendered per insurer, so these are filled by
    // bodyFor() below; this default covers the single-insurer preview.
    carrierName: askInsurer.value?.carrierName ?? chosenInsurers.value[0]?.carrierName ?? '',
    carrierCode: askInsurer.value?.carrierCode ?? chosenInsurers.value[0]?.carrierCode ?? '',
    productName: c.productNote,
    premium: c.targetPremium !== null ? c.targetPremium.toLocaleString('th-TH') : '',
    status: c.statusLabel,
    stuckHours: String((c.daysWaiting ?? 0) * 24),
    rejectionReason: c.lostNote ?? '',
    lastUpdatedBE: c.statusChangedAt
      ? new Date(c.statusChangedAt).getFullYear() + 543 + ''
      : '',
  }
}

/** Addresses for ONE insurer: its ticked groups, de-duped, plus typed extras. */
function recipientsFor(insurerId: string, carrierCode: string): string[] {
  const out = new Set<string>()
  const ticked = askGroupIds.value[insurerId] ?? new Set<string>()
  for (const g of groupsFor(carrierCode)) {
    if (!ticked.has(g.id)) continue
    for (const e of g.emails) out.add(e.trim())
  }
  for (const e of (askExtraTo.value[insurerId] ?? '').split(/[,;]/)) {
    const t = e.trim()
    if (t) out.add(t)
  }
  return [...out].filter(Boolean)
}

function toggleAskInsurer(id: string): void {
  const next = new Set(askInsurerIds.value)
  next.has(id) ? next.delete(id) : next.add(id)
  askInsurerIds.value = next
}

function toggleAskGroup(insurerId: string, groupId: string): void {
  const cur = new Set(askGroupIds.value[insurerId] ?? [])
  cur.has(groupId) ? cur.delete(groupId) : cur.add(groupId)
  askGroupIds.value = { ...askGroupIds.value, [insurerId]: cur }
}

/** Insurers ticked but with nobody to send to — blocks the send. */
const insurersWithoutRecipients = computed(() =>
  chosenInsurers.value.filter((i) => recipientsFor(i.id, i.carrierCode).length === 0),
)

const totalRecipientCount = computed(() =>
  chosenInsurers.value.reduce((n, i) => n + recipientsFor(i.id, i.carrierCode).length, 0),
)

/** Apply a template, interpolating the case's variables. */
function applyTemplate(id: string): void {
  askTemplateId.value = id
  const tpl = templatesStore.templates.find((t: EmailTemplate) => t.id === id)
  if (!tpl) return
  const vars = caseVariables()
  askForm.value.subject = renderTemplate(tpl.subject, vars)
  askForm.value.body = renderTemplate(tpl.body, vars)
}

/**
 * Open the composer.
 *
 * `insurer` preselects just that carrier (the per-row button); passing null
 * preselects every insurer not yet asked, which is the normal "shop this
 * around" case.
 */
function openAsk(insurer: SupportCaseInsurerRow | null): void {
  askInsurer.value = insurer
  askFiles.value = []
  sendAt.value = ''
  showSchedule.value = false
  showTemplatePicker.value = false
  showCc.value = false
  showAttachments.value = false
  showRecipientConfig.value = false
  error.value = null

  const targets = insurer
    ? [insurer]
    : selectableInsurers.value.filter((i) => i.state === 'pending')
  askInsurerIds.value = new Set((targets.length ? targets : selectableInsurers.value).map((i) => i.id))

  // Pre-tick each carrier's default group(s) so the common case is one click.
  const groupSel: Record<string, Set<string>> = {}
  const extras: Record<string, string> = {}
  for (const i of selectableInsurers.value) {
    groupSel[i.id] = new Set(groupsFor(i.carrierCode).filter((g) => g.isDefault).map((g) => g.id))
    extras[i.id] = ''
  }
  askGroupIds.value = groupSel
  askExtraTo.value = extras

  // Prefer a template whose label matches the product (e.g. "ประกันรถยนต์"),
  // else the first one; fall back to a plain draft when none are loaded.
  const tpls = templatesStore.templates
  const guess = tpls.find((t: EmailTemplate) =>
    props.caseRow.productNote && t.label
      ? t.label.split(/\s+/).some((w) => w.length > 2 && props.caseRow.productNote.includes(w))
      : false,
  )
  if (guess ?? tpls[0]) {
    applyTemplate((guess ?? tpls[0]).id)
  } else {
    askTemplateId.value = ''
    askForm.value.subject = `ขอใบเสนอราคา — ${props.caseRow.customerName} (${props.caseRow.caseNo})`
    // Use the {{carrierName}} token rather than a captured name: renderFor()
    // re-renders this per carrier, so one draft serves every selected insurer.
    askForm.value.body =
      `<p>เรียน ทีมงาน {{carrierName}}</p>` +
      `<p>รบกวนขอใบเสนอราคาสำหรับ ${props.caseRow.customerName} — ${props.caseRow.productNote}</p>`
  }
  askForm.value.cc = ''

  showAsk.value = true
  void nextTick(() => askPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}

/** Re-attach a file already stored on the case (#5). */
async function attachExisting(f: CaseFile): Promise<void> {
  if (askFiles.value.some((a) => a.attachmentName === f.name)) return
  reattaching.value = f.id
  error.value = null
  try {
    const ref = (await reattachCaseFile(props.caseRow.id, f.id)).data
    askFiles.value = [...askFiles.value, ref]
  } catch (e) {
    error.value = errMessage(e, 'แนบไฟล์เดิมไม่สำเร็จ')
  } finally {
    reattaching.value = null
  }
}

function removeAskFile(path: string): void {
  askFiles.value = askFiles.value.filter((a) => a.attachmentPath !== path)
}

/** Quick presets so the common cases don't need the date picker. */
function schedulePreset(hours: number): void {
  const d = new Date(Date.now() + hours * 3_600_000)
  // datetime-local wants local time without the timezone suffix.
  const pad = (n: number) => String(n).padStart(2, '0')
  sendAt.value = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
  showSchedule.value = true
}

const scheduleLabel = computed(() => {
  if (!sendAt.value) return ''
  const d = new Date(sendAt.value)
  if (Number.isNaN(d.getTime())) return ''
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543} ${pad(d.getHours())}:${pad(d.getMinutes())}`
})

async function onPickFile(e: Event): Promise<void> {
  const input = e.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  uploading.value = true
  error.value = null
  try {
    askFiles.value = [...askFiles.value, await uploadMailAttachment(file)]
  } catch (e2) {
    error.value = errMessage(e2, 'อัปโหลดไฟล์ไม่สำเร็จ')
  } finally {
    uploading.value = false
  }
}

const askValid = computed(
  () =>
    chosenInsurers.value.length > 0 &&
    insurersWithoutRecipients.value.length === 0 &&
    askForm.value.subject.trim() !== '',
)

/** The template currently driving subject + body, for the badge. */
const activeTemplate = computed(() =>
  templatesStore.templates.find((t: EmailTemplate) => t.id === askTemplateId.value) ?? null,
)

/** Re-render the template per carrier so {{carrierName}} is right for each. */
function renderFor(insurer: SupportCaseInsurerRow, field: 'subject' | 'body'): string {
  const tpl = templatesStore.templates.find((t: EmailTemplate) => t.id === askTemplateId.value)
  const raw = tpl ? tpl[field] : askForm.value[field]
  return renderTemplate(raw, {
    ...caseVariables(),
    carrierName: insurer.carrierName,
    carrierCode: insurer.carrierCode,
  })
}

async function submitAsk(): Promise<void> {
  if (!askValid.value) return
  busy.value = true
  error.value = null
  try {
    // One send per insurer: each carries that carrier's own recipients and a
    // body rendered with its own {{carrierName}}.
    const sends = chosenInsurers.value.map((i) => ({
      insurerId: i.id,
      to: recipientsFor(i.id, i.carrierCode).join(', '),
      cc: askForm.value.cc.trim() || null,
      subject: renderFor(i, 'subject').trim(),
      body: renderFor(i, 'body'),
    }))
    const res = await requestQuotes(
      props.caseRow.id,
      sends,
      askFiles.value.length ? askFiles.value : undefined,
      sendAt.value ? new Date(sendAt.value).toISOString() : null,
    )
    emit('case-updated', res.data)

    // Partial success is normal — one bad address must not hide the rest.
    if (res.meta.failed.length) {
      error.value =
        `ส่งสำเร็จ ${res.meta.sent.length} บริษัท · ไม่สำเร็จ ` +
        res.meta.failed.map((f) => `${f.carrierCode ?? f.insurerId} (${f.error})`).join(', ')
    } else {
      showAsk.value = false
    }
    await loadMail()
  } catch (e) {
    error.value = errMessage(e, 'ส่งอีเมลไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Add a contact group (department) for a carrier ───────────────────────
// Insurers route different product types to different departments, so a
// carrier commonly has several address groups. The seeder only created
// `new_business` per carrier, and nothing else in the app manages groups, so
// staff can add the rest here — where they discover they need them.
const addingGroupFor = ref<string | null>(null)
const groupForm = ref({
  name: '',
  emails: '',
  department: 'underwriting' as ContactDepartment,
})
const DEPARTMENTS = DEPARTMENT_LABELS

function openAddGroup(insurer: SupportCaseInsurerRow): void {
  addingGroupFor.value = insurer.id
  groupForm.value = {
    name: `${insurer.carrierCode} — Underwriting`,
    emails: '',
    department: 'underwriting',
  }
  error.value = null
}

function onGroupDepartmentChange(insurer: SupportCaseInsurerRow, dep: ContactDepartment): void {
  groupForm.value.department = dep
  // Keep the suggested name in step with the department unless it was edited.
  groupForm.value.name = `${insurer.carrierCode} — ${DEPARTMENTS[dep].split(' / ')[0]}`
}

const groupFormValid = computed(
  () => groupForm.value.name.trim() !== '' && groupForm.value.emails.trim() !== '',
)

async function saveGroup(insurer: SupportCaseInsurerRow): Promise<void> {
  if (!groupFormValid.value) return
  busy.value = true
  error.value = null
  try {
    const emails = groupForm.value.emails
      .split(/[,;\s]+/)
      .map((e) => e.trim())
      .filter(Boolean)
    const created = await contactsStore.addGroup({
      carrierCode: insurer.carrierCode,
      name: groupForm.value.name.trim(),
      emails,
      department: groupForm.value.department,
      // Empty = serves every insurance type; narrowing is a later refinement.
      insuranceTypes: [],
      isDefault: false,
      active: true,
    })
    // Tick it straight away — the operator added it because they want it now.
    if (created?.id) toggleAskGroup(insurer.id, created.id)
    addingGroupFor.value = null
  } catch (e) {
    error.value = errMessage(e, 'เพิ่มกลุ่มอีเมลไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

/**
 * Grow a textarea to fit its content, so an email body isn't read through a
 * 8-row porthole. Capped so a very long body still leaves the send button
 * reachable without a long scroll.
 */
function autoGrow(e: Event): void {
  const el = e.target as HTMLTextAreaElement
  el.style.height = 'auto'
  el.style.height = Math.min(el.scrollHeight, 520) + 'px'
}

/** Size a textarea on first render too — v-model alone won't fire `input`.
 *  Typed loosely because Vue's VNodeRef passes a ComponentPublicInstance too. */
function autoGrowEl(el: unknown): void {
  const ta = el as HTMLTextAreaElement | null
  if (!ta || typeof ta.scrollHeight !== 'number') return
  void nextTick(() => {
    ta.style.height = 'auto'
    ta.style.height = Math.min(ta.scrollHeight, 520) + 'px'
  })
}

// ── Template editor ──────────────────────────────────────────────────────
// Restores the create/edit/delete + variable-insertion + preview the old page
// had. Built-ins can be edited but not deleted (the store enforces this too).
const showEditor = ref(false)
const editorPanel = ref<HTMLElement | null>(null)
const editorId = ref<string | null>(null)
const editorForm = ref({ label: '', subject: '', body: '' })
const editorBodyRef = ref<HTMLTextAreaElement | null>(null)
const editorSubjectRef = ref<HTMLInputElement | null>(null)
const editorFocus = ref<'subject' | 'body'>('body')
const confirmDeleteId = ref<string | null>(null)

const editorIsNew = computed(() => editorId.value === null)
const editorTemplate = computed(() =>
  templatesStore.templates.find((t: EmailTemplate) => t.id === editorId.value) ?? null,
)
const editorIsBuiltIn = computed(() => editorTemplate.value?.isBuiltIn ?? false)
const editorValid = computed(
  () => editorForm.value.label.trim() !== '' && editorForm.value.subject.trim() !== '',
)

/** Live preview against THIS case, so variables are checked with real data. */
const editorPreview = computed(() => {
  const vars = caseVariables()
  return {
    subject: renderTemplate(editorForm.value.subject, vars),
    body: renderTemplate(editorForm.value.body, vars),
  }
})

function openEditor(id: string | null): void {
  editorId.value = id
  confirmDeleteId.value = null
  error.value = null
  const t = id ? templatesStore.templates.find((x: EmailTemplate) => x.id === id) : null
  editorForm.value = t
    ? { label: t.label, subject: t.subject, body: t.body }
    : { label: '', subject: '', body: '' }
  showEditor.value = true
  void nextTick(() => editorPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}

function varToken(name: string): string {
  return `{{${name}}}`
}

/** Rendered as literal text in the hint — nesting braces inside a Vue
 *  interpolation breaks the template compiler. */
const caseIdToken = varToken('caseId')

/** Insert a variable at the caret of whichever field was last focused. */
function insertVariable(name: string): void {
  const token = varToken(name)
  const field = editorFocus.value
  const el = field === 'subject' ? editorSubjectRef.value : editorBodyRef.value
  const current = editorForm.value[field]
  if (!el) {
    editorForm.value[field] = current + token
    return
  }
  const start = el.selectionStart ?? current.length
  const end = el.selectionEnd ?? current.length
  editorForm.value[field] = current.slice(0, start) + token + current.slice(end)
  void nextTick(() => {
    el.focus()
    const pos = start + token.length
    el.setSelectionRange(pos, pos)
  })
}

async function saveTemplate(): Promise<void> {
  if (!editorValid.value) return
  busy.value = true
  error.value = null
  try {
    const payload = {
      label: editorForm.value.label.trim(),
      subject: editorForm.value.subject.trim(),
      body: editorForm.value.body,
      // The composer only uses label/subject/body; the rest keep the existing
      // value on edit, or a sensible default on create.
      desc: editorTemplate.value?.desc ?? '',
      icon: editorTemplate.value?.icon ?? 'pi pi-envelope',
      department: editorTemplate.value?.department ?? 'new_business',
    }
    if (editorId.value) {
      await templatesStore.updateTemplate(editorId.value, payload)
      // Re-apply so the open composer picks up the edit immediately.
      if (askTemplateId.value === editorId.value) applyTemplate(editorId.value)
    } else {
      const created = await templatesStore.addTemplate(payload)
      if (created?.id) applyTemplate(created.id)
    }
    showEditor.value = false
  } catch (e) {
    error.value = errMessage(e, 'บันทึกแม่แบบไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

async function deleteTemplate(): Promise<void> {
  if (!confirmDeleteId.value) return
  busy.value = true
  error.value = null
  try {
    await templatesStore.removeTemplate(confirmDeleteId.value)
    if (askTemplateId.value === confirmDeleteId.value) askTemplateId.value = ''
    confirmDeleteId.value = null
    showEditor.value = false
  } catch (e) {
    error.value = errMessage(e, 'ลบแม่แบบไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Forward a quotation ──────────────────────────────────────────────────
const showForward = ref(false)
const forwardForm = ref({ to: '', cc: '', subject: '', body: '' })
const forwardIds = ref<string[]>([])
const forwardPanel = ref<HTMLElement | null>(null)

/** Every stored inbound file across all threads — what we can forward. */
const forwardable = computed(() => {
  const out: Array<CaseMailAttachment & { carrierCode: string | null }> = []
  for (const t of threads.value) {
    for (const m of t.messages) {
      if (m.direction !== 'inbound') continue
      for (const a of m.attachments) {
        if (a.available) out.push({ ...a, carrierCode: t.carrierCode })
      }
    }
  }
  return out
})

function openForward(preselect?: string): void {
  const c = props.caseRow
  forwardIds.value = preselect ? [preselect] : []
  error.value = null
  forwardForm.value = {
    to: c.customerEmail ?? '',
    cc: '',
    subject: `ใบเสนอราคา — ${c.customerName} (${c.caseNo})`,
    body:
      `<p>เรียน คุณ${c.agentName ?? 'ตัวแทน'}</p>` +
      `<p>ขอส่งใบเสนอราคาสำหรับลูกค้า ${c.customerName} ตามไฟล์แนบ</p>` +
      `<p>รบกวนแจ้งผลการตัดสินใจของลูกค้าด้วยครับ/ค่ะ</p>`,
  }
  showForward.value = true
  void nextTick(() => forwardPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}

function toggleForwardId(id: string): void {
  forwardIds.value = forwardIds.value.includes(id)
    ? forwardIds.value.filter((x) => x !== id)
    : [...forwardIds.value, id]
}

const forwardValid = computed(
  () => forwardForm.value.to.trim() !== '' && forwardIds.value.length > 0,
)

async function submitForward(): Promise<void> {
  if (!forwardValid.value) return
  busy.value = true
  error.value = null
  try {
    const res = await forwardQuote(props.caseRow.id, {
      to: forwardForm.value.to.trim(),
      cc: forwardForm.value.cc.trim() || null,
      subject: forwardForm.value.subject.trim(),
      body: forwardForm.value.body,
      attachmentIds: forwardIds.value,
    })
    emit('case-updated', res.data)
    showForward.value = false
    await loadMail()
  } catch (e) {
    error.value = errMessage(e, 'ส่งต่อไม่สำเร็จ')
  } finally {
    busy.value = false
  }
}

// ── Helpers ──────────────────────────────────────────────────────────────
async function openAttachment(a: CaseMailAttachment): Promise<void> {
  try {
    await downloadCaseAttachment(props.caseRow.id, a.id, a.name, 'open')
  } catch (e) {
    error.value = errMessage(e, 'เปิดไฟล์ไม่สำเร็จ')
  }
}

function fmtBytes(n: number | null): string {
  if (n === null || n === 0) return ''
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(0)} KB`
  return `${(n / 1024 / 1024).toFixed(1)} MB`
}

function fmtWhen(iso: string | null): string {
  if (!iso) return ''
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return ''
  const pad = (x: number) => String(x).padStart(2, '0')
  return `${d.getDate()}/${d.getMonth() + 1}/${d.getFullYear() + 543} ${pad(d.getHours())}:${pad(d.getMinutes())}`
}

/** Strip HTML to a short preview — the body is stored as HTML. */
function preview(html: string): string {
  const text = html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim()
  return text.length > 180 ? text.slice(0, 180) + '…' : text
}

const canForward = computed(() => forwardable.value.length > 0)
</script>

<template>
  <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
      <h2 class="text-sm font-semibold text-slate-800">อีเมลขอใบเสนอราคา</h2>
      <button
        v-if="selectableInsurers.length"
        type="button"
        class="rounded-lg bg-white px-3 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50"
        data-testid="open-ask-all"
        @click="openAsk(null)"
      >
        <i class="pi pi-envelope mr-1 text-[10px]" />
        ขอราคาหลายบริษัท
      </button>
      <button
        v-if="canForward"
        type="button"
        class="rounded-lg bg-brand-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-brand-700"
        data-testid="open-forward"
        @click="openForward()"
      >
        <i class="pi pi-send mr-1 text-[10px]" />
        ส่งต่อใบเสนอราคา
      </button>
    </header>

    <div v-if="error" class="border-b border-rose-100 bg-rose-50 px-4 py-2 text-sm text-rose-700">
      {{ error }}
    </div>

    <!-- Per-insurer rows: ask, or see where the reply stands. -->
    <ul class="divide-y divide-slate-100">
      <li
        v-for="ins in caseRow.insurers ?? []"
        :key="ins.id"
        class="flex flex-wrap items-center gap-2 px-4 py-3"
      >
        <div class="min-w-0 flex-1">
          <span class="cursor-help font-medium text-slate-800" :title="ins.carrierName">{{ ins.carrierCode }}</span>
          <span class="ml-1 text-xs text-slate-400">{{ ins.carrierName }}</span>
        </div>
        <button
          type="button"
          :disabled="busy"
          class="rounded-lg bg-white px-3 py-1.5 text-xs text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50"
          :data-testid="`ask-${ins.carrierCode}`"
          @click="openAsk(ins)"
        >
          <i class="pi pi-envelope mr-1 text-[10px]" />
          {{ ins.askedAt ? 'ส่งอีเมลอีกครั้ง' : 'ส่งอีเมลขอราคา' }}
        </button>
      </li>
      <li v-if="!(caseRow.insurers ?? []).length" class="px-4 py-6 text-center text-sm text-slate-400">
        ยังไม่ได้เลือกบริษัทประกัน — แก้ไขได้ในหน้าเคส
      </li>
    </ul>

    <!-- Threads -->
    <div class="border-t border-slate-100">
      <div v-if="loading" class="px-4 py-6 text-center text-sm text-slate-400">
        <i class="pi pi-spin pi-spinner mr-2" />กำลังโหลดอีเมล…
      </div>
      <template v-else>
        <article
          v-for="t in threads"
          :key="t.id"
          class="border-b border-slate-100 last:border-b-0"
        >
          <header class="flex flex-wrap items-baseline gap-2 bg-slate-50/60 px-4 py-2">
            <span
              v-if="t.carrierCode"
              class="cursor-help rounded bg-slate-200 px-1.5 py-0.5 text-xs text-slate-700"
              :title="t.carrierName ?? t.carrierCode"
            >{{ t.carrierCode }}</span>
            <span class="min-w-0 flex-1 truncate text-xs text-slate-600">{{ t.subject }}</span>
            <span class="text-xs text-slate-400">{{ fmtWhen(t.lastMessageAt) }}</span>
          </header>

          <ul class="divide-y divide-slate-50">
            <li v-for="m in t.messages" :key="m.id" class="px-4 py-2.5">
              <div class="flex flex-wrap items-baseline gap-2">
                <span
                  :class="['rounded px-1.5 py-0.5 text-[10px]',
                    m.direction === 'inbound' ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700']"
                >{{ m.direction === 'inbound' ? 'ได้รับ' : 'ส่งออก' }}</span>
                <span class="min-w-0 flex-1 truncate text-xs text-slate-500">
                  {{ m.direction === 'inbound' ? m.fromAddress : m.toAddresses }}
                </span>
                <span class="text-xs text-slate-400">{{ fmtWhen(m.sentAt ?? m.receivedAt) }}</span>
              </div>

              <p v-if="m.status === 'failed'" class="mt-1 text-xs text-rose-600">
                <i class="pi pi-exclamation-triangle mr-1" />ส่งไม่สำเร็จ{{ m.error ? `: ${m.error}` : '' }}
              </p>
              <p class="mt-1 text-sm text-slate-600">{{ preview(m.content) }}</p>

              <!-- Attachments: the insurer's PDF is the deliverable. -->
              <div v-if="m.attachments.length" class="mt-2 flex flex-wrap gap-2">
                <template v-for="a in m.attachments" :key="a.id">
                  <button
                    v-if="a.available"
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-700 hover:bg-slate-50"
                    :data-testid="`attachment-${a.id}`"
                    @click="openAttachment(a)"
                  >
                    <i class="pi pi-file-pdf text-rose-500" />
                    <span class="max-w-[14rem] truncate">{{ a.name }}</span>
                    <span class="text-slate-400">{{ fmtBytes(a.sizeBytes) }}</span>
                  </button>
                  <span
                    v-else
                    class="inline-flex items-center gap-1.5 rounded-lg border border-dashed border-slate-200 px-2 py-1 text-xs text-slate-400"
                    :title="a.direction === 'inbound' ? 'ดาวน์โหลดไฟล์ไม่สำเร็จ — ระบบจะลองใหม่' : 'ไฟล์ที่แนบไปกับอีเมลขาออก'"
                  >
                    <i class="pi pi-file" />
                    <span class="max-w-[14rem] truncate">{{ a.name }}</span>
                  </span>
                </template>
              </div>

              <div v-if="m.direction === 'inbound' && m.attachments.some((a) => a.available)" class="mt-2">
                <button
                  type="button"
                  class="text-xs text-brand-600 hover:underline"
                  @click="openForward(m.attachments.find((a) => a.available)?.id)"
                >ส่งต่อไฟล์นี้ให้ตัวแทน →</button>
              </div>
            </li>
          </ul>
        </article>

        <p v-if="!threads.length" class="px-4 py-6 text-center text-sm text-slate-400">
          ยังไม่มีอีเมลในเคสนี้
        </p>
      </template>
    </div>

    <!-- ── Template editor ──────────────────────────────────────────────
         In-page rather than a modal, and placed ABOVE the composer: it has a
         live preview rendered against the open case, which a modal would hide
         behind itself. The indigo surface marks it as a different mode — you
         are editing a reusable template, not writing this one email. -->
    <section
      v-if="showEditor"
      ref="editorPanel"
      class="border-y-2 border-indigo-300 bg-indigo-50 p-4"
      data-testid="template-editor"
    >
      <div class="mb-1 flex items-center justify-between">
        <h3 class="flex items-center gap-2 text-sm font-semibold text-indigo-900">
          <span class="rounded bg-indigo-200 px-1.5 py-0.5 text-[10px] font-medium text-indigo-900">
            แม่แบบ
          </span>
          {{ editorIsNew ? 'สร้างแม่แบบอีเมล' : 'แก้ไขแม่แบบ' }}
          <span
            v-if="!editorIsNew && editorId === askTemplateId"
            class="ml-1 rounded bg-brand-100 px-1.5 text-[10px] text-brand-700"
          >กำลังใช้อยู่</span>
          <span v-if="editorIsBuiltIn" class="ml-1 rounded bg-slate-200 px-1.5 text-[10px] text-slate-600">
            แม่แบบระบบ
          </span>
        </h3>
        <button
          type="button"
          class="text-xs text-slate-500 hover:text-slate-700"
          @click="showEditor = false"
        ><i class="pi pi-times text-[10px]" /> ปิด</button>
      </div>

      <p class="mt-0.5 text-xs text-indigo-700">
        แม่แบบใช้ซ้ำได้กับทุกเคส — การแก้ที่นี่มีผลกับอีเมลฉบับต่อ ๆ ไปด้วย
      </p>

      <label class="mt-3 block text-xs font-medium text-slate-500">
        ชื่อแม่แบบ <span class="text-rose-500">*</span>
      </label>
      <input
        v-model="editorForm.label"
        type="text"
        placeholder="เช่น ขอราคา ประกันรถยนต์"
        class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        data-testid="editor-label"
      />

      <label class="mt-3 block text-xs font-medium text-slate-500">
        หัวข้อ <span class="text-rose-500">*</span>
      </label>
      <input
        ref="editorSubjectRef"
        v-model="editorForm.subject"
        type="text"
        class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 font-mono text-xs focus:border-brand-400 focus:outline-none"
        data-testid="editor-subject"
        @focus="editorFocus = 'subject'"
      />
      <p class="mt-1 text-[11px] text-slate-400">
        แนะนำให้มี <code>{{ caseIdToken }}</code> ในหัวข้อ — ระบบใช้เลขเคสจับคู่อีเมลตอบกลับอัตโนมัติ
        (ถ้าไม่ใส่ ระบบจะเติมให้ท้ายหัวข้อ)
      </p>

      <label class="mt-3 block text-xs font-medium text-slate-500">เนื้อหา (HTML)</label>
      <textarea
        ref="editorBodyRef"
        v-model="editorForm.body"
        rows="6"
        class="mt-1 w-full resize-y overflow-hidden rounded-lg border border-slate-200 px-3 py-2 font-mono text-xs focus:border-brand-400 focus:outline-none"
        data-testid="editor-body"
        @focus="editorFocus = 'body'"
        @input="autoGrow"
      />

      <!-- Variable palette — inserts at the caret of the last-focused field. -->
      <div class="mt-2">
        <div class="mb-1 text-[11px] text-slate-500">
          แทรกตัวแปร (คลิกเพื่อใส่ใน{{ editorFocus === 'subject' ? 'หัวข้อ' : 'เนื้อหา' }})
        </div>
        <div class="flex flex-wrap gap-1">
          <button
            v-for="v in TEMPLATE_VARIABLES"
            :key="v.name"
            type="button"
            class="rounded border border-slate-200 bg-white px-1.5 py-0.5 text-[11px] text-slate-600 hover:border-brand-300 hover:text-brand-700"
            :data-testid="`var-${v.name}`"
            @click="insertVariable(v.name)"
          >
            {{ v.label }}
          </button>
        </div>
      </div>

      <!-- Preview against THIS case, so variables are checked with real data. -->
      <div class="mt-3 rounded-lg border border-slate-200 bg-white p-3">
        <div class="mb-1 text-[11px] font-medium text-slate-500">ตัวอย่างจากเคสนี้</div>
        <div class="text-xs font-medium text-slate-800">{{ editorPreview.subject || '—' }}</div>
        <!-- eslint-disable-next-line vue/no-v-html -->
        <div class="prose prose-sm mt-1 max-w-none text-xs text-slate-600" v-html="editorPreview.body" />
      </div>

      <div class="mt-3 flex flex-wrap items-center justify-end gap-2">
        <template v-if="confirmDeleteId">
          <span class="mr-auto text-xs text-rose-700">ยืนยันลบแม่แบบนี้?</span>
          <button
            type="button"
            class="rounded-lg px-3 py-1.5 text-xs text-slate-600 hover:bg-slate-100"
            @click="confirmDeleteId = null"
          >ยกเลิก</button>
          <button
            type="button"
            :disabled="busy"
            class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-rose-700 disabled:opacity-40"
            data-testid="confirm-delete-template"
            @click="deleteTemplate"
          >ลบ</button>
        </template>
        <template v-else>
          <button
            v-if="!editorIsNew && !editorIsBuiltIn"
            type="button"
            class="mr-auto text-xs text-rose-600 hover:underline"
            data-testid="delete-template"
            @click="confirmDeleteId = editorId"
          ><i class="pi pi-trash mr-0.5 text-[10px]" />ลบแม่แบบ</button>
          <span v-else-if="editorIsBuiltIn" class="mr-auto text-[11px] text-slate-400">
            แม่แบบระบบ แก้ไขได้ แต่ลบไม่ได้
          </span>
          <button
            type="button"
            :disabled="busy || !editorValid"
            class="rounded-lg bg-brand-600 px-4 py-1.5 text-xs font-medium text-white hover:bg-brand-700 disabled:opacity-40"
            data-testid="save-template"
            @click="saveTemplate"
          >
            <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-[10px]" />
            บันทึก
          </button>
        </template>
      </div>
    </section>
    <!-- ── Ask: in-page composer (was a modal overlay) ──────────────── -->
    <section
      v-if="showAsk"
      ref="askPanel"
      class="border-t-2 border-brand-200 bg-brand-50/30 p-4"
      data-testid="ask-panel"
    >
      <div>
        <div class="mb-1 flex items-center justify-between">
          <h3 class="text-sm font-semibold text-slate-800">
            ขอใบเสนอราคา
            <span v-if="chosenInsurers.length" class="text-slate-400">
              ({{ chosenInsurers.length }} บริษัท)
            </span>
          </h3>
          <button
            type="button"
            class="text-xs text-slate-500 hover:text-slate-700"
            @click="showAsk = false"
          ><i class="pi pi-times text-[10px]" /> ยกเลิก</button>
        </div>
        <p class="mt-0.5 text-xs text-slate-500">
          การตอบกลับจะเข้าเคสนี้อัตโนมัติ พร้อมไฟล์แนบที่บริษัทส่งมา
        </p>

        <!-- Template leads: it is the first decision and it rewrites subject
             AND body, so it reads as a control, not a caption. -->
        <label class="mt-4 block text-xs font-medium text-slate-500">แม่แบบอีเมล</label>
        <div class="mt-1 flex flex-wrap items-center gap-2">
          <select
            :value="askTemplateId"
            class="min-w-[16rem] flex-1 rounded-lg border-2 border-brand-200 bg-white px-3 py-2 text-sm font-medium text-slate-800 focus:border-brand-400 focus:outline-none"
            data-testid="ask-template"
            @change="applyTemplate(($event.target as HTMLSelectElement).value)"
          >
            <option value="">— ร่างเอง (ไม่ใช้แม่แบบ) —</option>
            <option v-for="t in templatesStore.templates" :key="t.id" :value="t.id">
              {{ t.label }}
            </option>
          </select>
          <button
            v-if="askTemplateId"
            type="button"
            class="rounded-lg px-2 py-1.5 text-xs text-brand-600 hover:bg-brand-50"
            data-testid="edit-template"
            @click="openEditor(askTemplateId)"
          ><i class="pi pi-pencil mr-0.5 text-[10px]" />แก้ไข</button>
          <button
            type="button"
            class="rounded-lg px-2 py-1.5 text-xs text-brand-600 hover:bg-brand-50"
            data-testid="new-template"
            @click="openEditor(null)"
          ><i class="pi pi-plus mr-0.5 text-[10px]" />สร้างใหม่</button>
        </div>
        <p v-if="!templatesStore.templates.length" class="mt-1 text-xs text-amber-600">
          ยังไม่มีแม่แบบในระบบ — กด "สร้างใหม่"
        </p>

        <!-- Recipients collapse to chips. Expanding every carrier's groups put
             ~1,700px of configuration ahead of the message; the defaults are
             right for nearly every send, so the detail hides behind a toggle. -->
        <div class="mt-3 flex flex-wrap items-baseline justify-between gap-2">
          <label class="text-xs font-medium text-slate-500">
            บริษัทที่จะส่ง <span class="text-rose-500">*</span>
          </label>
          <button
            type="button"
            class="text-xs text-brand-600 hover:underline"
            data-testid="toggle-recipient-config"
            @click="showRecipientConfig = !showRecipientConfig"
          >
            <i :class="['mr-0.5 text-[10px]', showRecipientConfig ? 'pi pi-chevron-up' : 'pi pi-cog']" />
            {{ showRecipientConfig ? 'ซ่อนการตั้งค่าอีเมล' : 'ตั้งค่าอีเมลรายบริษัท' }}
          </button>
        </div>

        <!-- Collapsed: one chip per carrier, toggled by clicking. -->
        <div v-if="!showRecipientConfig" class="mt-1">
          <div
            class="flex min-h-[2.5rem] flex-wrap items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2 py-1.5"
            data-testid="ask-insurer-chips"
          >
            <button
              v-for="ins in selectableInsurers"
              :key="ins.id"
              type="button"
              :title="ins.carrierName"
              :class="['inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium transition',
                askInsurerIds.has(ins.id)
                  ? 'bg-brand-100 text-brand-800'
                  : 'bg-slate-100 text-slate-400 line-through']"
              :data-testid="`ask-insurer-${ins.carrierCode}`"
              @click="toggleAskInsurer(ins.id)"
            >
              <i :class="['text-[9px]', askInsurerIds.has(ins.id) ? 'pi pi-check' : 'pi pi-times']" />
              {{ ins.carrierCode }}
            </button>
          </div>
          <p class="mt-1 text-xs text-slate-500">
            {{ chosenInsurers.length }} บริษัท · {{ totalRecipientCount }} อีเมล
            <span class="text-slate-400">— คลิกชื่อย่อเพื่อเลือก/ยกเลิก</span>
          </p>
        </div>

        <!-- Expanded: the original per-carrier group configuration. -->
        <div v-else class="mt-1 space-y-2" data-testid="ask-insurers">
          <div
            v-for="ins in selectableInsurers"
            :key="ins.id"
            :class="['rounded-lg border px-3 py-2',
              askInsurerIds.has(ins.id) ? 'border-brand-300 bg-white' : 'border-slate-200 bg-slate-50/60']"
          >
            <label class="flex cursor-pointer items-center gap-2 text-sm">
              <input
                type="checkbox"
                :checked="askInsurerIds.has(ins.id)"
                @change="toggleAskInsurer(ins.id)"
              />
              <span class="cursor-help font-medium text-slate-800" :title="ins.carrierName">{{ ins.carrierCode }}</span>
              <span class="text-xs text-slate-400">{{ ins.carrierName }}</span>
              <span v-if="ins.askedAt" class="ml-auto rounded bg-slate-100 px-1.5 text-[10px] text-slate-500">
                เคยส่งแล้ว
              </span>
            </label>

            <template v-if="askInsurerIds.has(ins.id)">
              <div v-if="groupsFor(ins.carrierCode).length" class="mt-2 space-y-1 pl-6">
                <label
                  v-for="g in groupsFor(ins.carrierCode)"
                  :key="g.id"
                  class="flex cursor-pointer items-start gap-2 text-xs"
                >
                  <input
                    type="checkbox"
                    class="mt-0.5"
                    :checked="(askGroupIds[ins.id] ?? new Set()).has(g.id)"
                    :data-testid="`ask-group-${g.id}`"
                    @change="toggleAskGroup(ins.id, g.id)"
                  />
                  <span class="min-w-0 flex-1">
                    <span class="text-slate-700">{{ g.name }}</span>
                    <span v-if="g.isDefault" class="ml-1 rounded bg-emerald-50 px-1 text-[10px] text-emerald-700">ค่าเริ่มต้น</span>
                    <span class="block truncate text-slate-500">{{ g.emails.join(', ') }}</span>
                  </span>
                </label>
              </div>
              <p v-else class="mt-1 pl-6 text-xs text-amber-600">
                ยังไม่มีกลุ่มอีเมลของ {{ ins.carrierCode }} — เพิ่มด้านล่าง หรือพิมพ์เอง
              </p>

              <div class="mt-1.5 pl-6">
                <button
                  v-if="addingGroupFor !== ins.id"
                  type="button"
                  class="text-[11px] text-brand-600 hover:underline"
                  :data-testid="`add-group-${ins.carrierCode}`"
                  @click="openAddGroup(ins)"
                ><i class="pi pi-plus mr-0.5 text-[9px]" />เพิ่มกลุ่มอีเมล (แผนกอื่น)</button>

                <div v-else class="rounded-lg border border-brand-200 bg-white p-2">
                  <label class="block text-[11px] text-slate-500">แผนก</label>
                  <select
                    :value="groupForm.department"
                    class="mt-0.5 w-full rounded border border-slate-200 px-2 py-1 text-xs focus:border-brand-400 focus:outline-none"
                    :data-testid="`group-dept-${ins.carrierCode}`"
                    @change="onGroupDepartmentChange(ins, ($event.target as HTMLSelectElement).value as ContactDepartment)"
                  >
                    <option v-for="(label, key) in DEPARTMENTS" :key="key" :value="key">{{ label }}</option>
                  </select>
                  <label class="mt-1.5 block text-[11px] text-slate-500">ชื่อกลุ่ม</label>
                  <input
                    v-model="groupForm.name"
                    type="text"
                    class="mt-0.5 w-full rounded border border-slate-200 px-2 py-1 text-xs focus:border-brand-400 focus:outline-none"
                  />
                  <label class="mt-1.5 block text-[11px] text-slate-500">อีเมล (คั่นด้วย , หรือเว้นวรรค)</label>
                  <input
                    v-model="groupForm.emails"
                    type="text"
                    placeholder="uw1@carrier.co.th, uw2@carrier.co.th"
                    class="mt-0.5 w-full rounded border border-slate-200 px-2 py-1 text-xs focus:border-brand-400 focus:outline-none"
                    :data-testid="`group-emails-${ins.carrierCode}`"
                  />
                  <div class="mt-2 flex gap-2">
                    <button
                      type="button"
                      :disabled="busy || !groupFormValid"
                      class="rounded bg-brand-600 px-2 py-1 text-[11px] font-medium text-white hover:bg-brand-700 disabled:opacity-40"
                      :data-testid="`save-group-${ins.carrierCode}`"
                      @click="saveGroup(ins)"
                    >บันทึกกลุ่ม</button>
                    <button
                      type="button"
                      class="rounded px-2 py-1 text-[11px] text-slate-500 hover:bg-slate-50"
                      @click="addingGroupFor = null"
                    >ยกเลิก</button>
                  </div>
                </div>
              </div>

              <input
                :value="askExtraTo[ins.id] ?? ''"
                type="text"
                placeholder="เพิ่มอีเมลอื่น (คั่นด้วย ,)"
                class="mt-1.5 ml-6 w-[calc(100%-1.5rem)] rounded-lg border border-slate-200 px-2 py-1 text-xs focus:border-brand-400 focus:outline-none"
                :data-testid="`ask-extra-${ins.carrierCode}`"
                @input="askExtraTo = { ...askExtraTo, [ins.id]: ($event.target as HTMLInputElement).value }"
              />
            </template>
          </div>
        </div>

        <p v-if="insurersWithoutRecipients.length" class="mt-2 text-xs text-rose-600">
          <i class="pi pi-exclamation-circle mr-0.5" />
          ยังไม่มีผู้รับ: {{ insurersWithoutRecipients.map((i) => i.carrierCode).join(', ') }}
        </p>
        <p v-else-if="chosenInsurers.length" class="mt-2 text-xs text-slate-500">
          จะส่ง {{ chosenInsurers.length }} ฉบับ ถึง {{ totalRecipientCount }} อีเมล
        </p>

        <div v-if="showCc">
          <label class="mt-3 block text-xs font-medium text-slate-500">สำเนาถึง (CC)</label>
          <input
            v-model="askForm.cc"
            type="text"
            class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
            data-testid="ask-cc"
          />
        </div>

        <div class="mt-3 flex flex-wrap items-baseline justify-between gap-2">
          <label class="text-xs font-medium text-slate-500">
            หัวข้อ <span class="text-rose-500">*</span>
          </label>
          <!-- Which template produced this text, visible while writing. -->
          <span
            v-if="activeTemplate"
            class="inline-flex items-center gap-1 rounded-full bg-brand-50 px-2 py-0.5 text-[11px] text-brand-700 ring-1 ring-brand-200"
            data-testid="active-template-badge"
          >
            <i class="pi pi-file text-[9px]" />ใช้แม่แบบ: {{ activeTemplate.label }}
          </span>
          <span v-else class="text-[11px] text-slate-400">ร่างเอง</span>
        </div>
        <input
          v-model="askForm.subject"
          type="text"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">เนื้อหา (HTML)</label>
        <textarea
          :ref="autoGrowEl"
          v-model="askForm.body"
          rows="6"
          class="mt-1 w-full resize-y overflow-hidden rounded-lg border border-slate-200 px-3 py-2 font-mono text-xs focus:border-brand-400 focus:outline-none"
          data-testid="ask-body"
          @input="autoGrow"
        />

        <!-- Secondary controls: one icon row instead of four open panels.
             Research on inbox composers is explicit that scheduling and
             formatting belong behind icons, not beside the message. -->
        <div class="mt-2 flex flex-wrap items-center gap-1 border-t border-slate-200 pt-2">
          <button
            type="button"
            :class="['rounded px-2 py-1 text-xs', showAttachments ? 'bg-slate-200 text-slate-800' : 'text-slate-500 hover:bg-slate-100']"
            data-testid="toggle-attachments"
            @click="showAttachments = !showAttachments"
          >
            <i class="pi pi-paperclip mr-1 text-[10px]" />ไฟล์แนบ
            <span v-if="askFiles.length" class="ml-0.5 font-medium">({{ askFiles.length }})</span>
          </button>
          <button
            type="button"
            :class="['rounded px-2 py-1 text-xs', showCc ? 'bg-slate-200 text-slate-800' : 'text-slate-500 hover:bg-slate-100']"
            data-testid="toggle-cc"
            @click="showCc = !showCc"
          ><i class="pi pi-users mr-1 text-[10px]" />CC</button>
          <button
            type="button"
            :class="['rounded px-2 py-1 text-xs', sendAt ? 'bg-amber-100 text-amber-800' : 'text-slate-500 hover:bg-slate-100']"
            data-testid="toggle-schedule"
            @click="showSchedule = !showSchedule"
          >
            <i class="pi pi-clock mr-1 text-[10px]" />{{ sendAt ? scheduleLabel : 'ตั้งเวลา' }}
          </button>
        </div>

        <div v-if="showAttachments" class="mt-2">
          <!-- Re-attach a file already on the case, instead of re-uploading. -->
          <div v-if="caseFiles.length" class="mt-1 flex flex-wrap gap-1" data-testid="case-files">
            <button
              v-for="f in caseFiles"
              :key="f.id"
              type="button"
              :disabled="reattaching === f.id || askFiles.some((a) => a.attachmentName === f.name)"
              class="inline-flex items-center gap-1 rounded border border-slate-200 bg-white px-1.5 py-0.5 text-[11px] text-slate-600 hover:border-brand-300 hover:text-brand-700 disabled:opacity-40"
              :data-testid="`reattach-${f.id}`"
              @click="attachExisting(f)"
            >
              <i v-if="reattaching === f.id" class="pi pi-spin pi-spinner text-[10px]" />
              <i v-else class="pi pi-paperclip text-[10px]" />
              {{ f.name }}
              <span class="text-slate-400">{{ fmtBytes(f.sizeBytes) }}</span>
            </button>
          </div>

          <input type="file" class="mt-1.5 block text-xs" :disabled="uploading" @change="onPickFile" />
          <p v-if="uploading" class="mt-1 text-xs text-slate-400">
            <i class="pi pi-spin pi-spinner mr-1" />กำลังอัปโหลด…
          </p>
          <ul v-if="askFiles.length" class="mt-2 space-y-1">
            <li
              v-for="f in askFiles"
              :key="f.attachmentPath"
              class="flex items-center gap-2 text-xs text-slate-600"
            >
              <i class="pi pi-paperclip" />
              <span class="min-w-0 flex-1 truncate">{{ f.attachmentName }}</span>
              <button
                type="button"
                class="text-slate-400 hover:text-rose-600"
                @click="removeAskFile(f.attachmentPath)"
              ><i class="pi pi-times text-[10px]" /></button>
            </li>
          </ul>
        </div>

        <!-- Scheduled send (#6). Zoho owns the timer, so this survives a
             reload — unlike the old page's in-browser setTimeout. -->
        <div v-if="showSchedule || sendAt" class="mt-2 rounded-lg bg-white p-2 ring-1 ring-slate-200">
          <div class="flex flex-wrap items-center gap-2">
            <label class="text-xs font-medium text-slate-500">เวลาส่ง</label>
            <button
              type="button"
              :class="['rounded px-2 py-0.5 text-[11px]',
                !sendAt ? 'bg-slate-800 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200']"
              data-testid="send-now"
              @click="sendAt = ''; showSchedule = false"
            >ส่งทันที</button>
            <button
              type="button"
              class="rounded bg-white px-2 py-0.5 text-[11px] text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
              @click="schedulePreset(1)"
            >อีก 1 ชม.</button>
            <button
              type="button"
              class="rounded bg-white px-2 py-0.5 text-[11px] text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50"
              data-testid="schedule-tomorrow"
              @click="schedulePreset(24)"
            >พรุ่งนี้</button>
            <button
              type="button"
              class="text-[11px] text-brand-600 hover:underline"
              @click="showSchedule = !showSchedule"
            >กำหนดเอง</button>
          </div>
          <input
            v-model="sendAt"
            type="datetime-local"
            class="mt-1.5 rounded-lg border border-slate-200 px-2 py-1 text-xs focus:border-brand-400 focus:outline-none"
            data-testid="schedule-at"
          />
          <p v-if="sendAt" class="mt-1 text-xs text-amber-700">
            <i class="pi pi-clock mr-0.5" />จะส่งเวลา {{ scheduleLabel }} — บริษัทจะยังไม่ถูกทำเครื่องหมายว่าส่งแล้วจนกว่าจะถึงเวลา
          </p>
        </div>

        <div class="mt-3 flex justify-end">
          <button
            type="button"
            :disabled="busy || uploading || !askValid"
            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
            data-testid="submit-ask"
            @click="submitAsk"
          >
            <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-xs" />
            {{ sendAt ? 'ตั้งเวลาส่ง' : 'ส่งอีเมล' }}{{ chosenInsurers.length > 1 ? ` ${chosenInsurers.length} ฉบับ` : '' }}
          </button>
        </div>
      </div>
    </section>


    <!-- ── Forward: in-page composer (was a modal overlay) ──────────── -->
    <section
      v-if="showForward"
      ref="forwardPanel"
      class="border-t-2 border-brand-200 bg-brand-50/30 p-4"
      data-testid="forward-panel"
    >
      <div>
        <div class="mb-1 flex items-center justify-between">
          <h3 class="text-sm font-semibold text-slate-800">ส่งต่อใบเสนอราคา</h3>
          <button
            type="button"
            class="text-xs text-slate-500 hover:text-slate-700"
            @click="showForward = false"
          ><i class="pi pi-times text-[10px]" /> ยกเลิก</button>
        </div>
        <p class="mt-0.5 text-xs text-slate-500">
          ส่งไฟล์เดิมจากบริษัทประกันต่อให้ตัวแทน/ลูกค้า โดยไม่แก้ไขไฟล์
        </p>

        <label class="mt-4 block text-xs font-medium text-slate-500">
          เลือกไฟล์ <span class="text-rose-500">*</span>
        </label>
        <ul class="mt-1 space-y-1">
          <li v-for="a in forwardable" :key="a.id">
            <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm hover:bg-slate-50">
              <input
                type="checkbox"
                :checked="forwardIds.includes(a.id)"
                :data-testid="`forward-pick-${a.id}`"
                @change="toggleForwardId(a.id)"
              />
              <i class="pi pi-file-pdf text-rose-500" />
              <span class="min-w-0 flex-1 truncate">{{ a.name }}</span>
              <span v-if="a.carrierCode" class="rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-600">
                {{ a.carrierCode }}
              </span>
              <span class="text-xs text-slate-400">{{ fmtBytes(a.sizeBytes) }}</span>
            </label>
          </li>
        </ul>

        <label class="mt-3 block text-xs font-medium text-slate-500">
          ถึง <span class="text-rose-500">*</span>
        </label>
        <input
          v-model="forwardForm.to"
          type="text"
          placeholder="อีเมลตัวแทนหรือลูกค้า"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
          data-testid="forward-to"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">สำเนาถึง (CC)</label>
        <input
          v-model="forwardForm.cc"
          type="text"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">หัวข้อ</label>
        <input
          v-model="forwardForm.subject"
          type="text"
          class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm focus:border-brand-400 focus:outline-none"
        />

        <label class="mt-3 block text-xs font-medium text-slate-500">เนื้อหา (HTML)</label>
        <textarea
          v-model="forwardForm.body"
          rows="6"
          class="mt-1 w-full resize-y rounded-lg border border-slate-200 px-3 py-2 font-mono text-xs focus:border-brand-400 focus:outline-none"
        />

        <p class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">
          <i class="pi pi-info-circle mr-1" />
          ต้องการส่งทาง LINE / WhatsApp แทน? กดที่ชื่อไฟล์ในรายการอีเมลเพื่อเปิดและบันทึกไฟล์ แล้วส่งเองได้เลย
        </p>

        <div class="mt-3 flex justify-end">
          <button
            type="button"
            :disabled="busy || !forwardValid"
            class="rounded-lg bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700 disabled:opacity-40"
            data-testid="submit-forward"
            @click="submitForward"
          >
            <i v-if="busy" class="pi pi-spin pi-spinner mr-1 text-xs" />
            ส่งต่อ
          </button>
        </div>
      </div>
    </section>
  </section>
</template>
