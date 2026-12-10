<template>
    <Head :title="can_edit ? 'KPI Entry' : 'KPI Review'" />
    <div class="d-flex flex-column gap-3">

        <!-- Breadcrumb -->
        <div class="d-flex align-center gap-2">
            <template v-if="is_central">
                <v-btn icon size="x-small" variant="text" color="medium-emphasis" @click="leave('/kpi-data')">
                    <v-icon size="18">mdi-arrow-left</v-icon>
                </v-btn>
                <span class="text-caption text-medium-emphasis cursor-pointer" @click="leave('/kpi-data')">KPI Data Editor</span>
                <v-icon size="12" color="medium-emphasis">mdi-chevron-right</v-icon>
                <span class="text-caption font-weight-medium">{{ province.name }}</span>
            </template>
            <span v-else class="text-subtitle-1 font-weight-bold">{{ can_edit ? 'KPI Entry' : 'KPI Review' }}</span>
        </div>

        <!-- Header: province, director, year -->
        <v-card border elevation="0" rounded="lg" class="overflow-hidden">
            <div class="d-flex flex-wrap">
                <div class="pa-4 d-flex align-center gap-3 flex-grow-1">
                    <v-avatar :color="tierColor(province.category)" size="44" rounded="lg">
                        <v-icon color="white" size="22">mdi-map-marker-outline</v-icon>
                    </v-avatar>
                    <div>
                        <div class="text-h6 font-weight-bold">{{ province.name }}</div>
                        <div class="d-flex align-center gap-2 mt-1">
                            <v-chip :color="tierColor(province.category)" size="x-small" variant="tonal" class="font-weight-medium text-uppercase">{{ province.category }}</v-chip>
                            <span class="text-caption text-medium-emphasis">·</span>
                            <span class="text-caption text-medium-emphasis">{{ director?.name ?? 'No provincial director' }}</span>
                        </div>
                    </div>
                </div>
                <v-divider vertical />
                <div class="pa-4">
                    <div class="filter-label mb-1">Reporting Year</div>
                    <div class="segmented">
                        <button v-for="yr in years" :key="yr" class="segmented-btn" :class="{ active: year === yr }" @click="changeYear(yr)">{{ yr }}</button>
                    </div>
                </div>
            </div>
            <v-divider />

            <!-- Quarter status: deadline / lock, and the director's approval -->
            <div class="period-strip">
                <div v-for="p in periods" :key="p.quarter" class="period-card">
                    <div class="d-flex align-center justify-space-between">
                        <span class="period-name">Q{{ p.quarter }}</span>
                        <v-chip size="x-small" :color="periodState(p).color" variant="tonal" class="font-weight-medium">
                            <v-icon start size="12">{{ periodState(p).icon }}</v-icon>{{ periodState(p).label }}
                        </v-chip>
                    </div>
                    <div class="text-caption text-medium-emphasis mt-1">{{ periodState(p).detail }}</div>
                    <div class="mt-2">
                        <div v-if="p.approval" class="text-caption text-success d-flex align-center gap-1">
                            <v-icon size="14">mdi-check-decagram</v-icon>
                            Approved by {{ p.approval.by }} · {{ formatDate(p.approval.at) }}
                        </div>
                        <div v-else class="text-caption text-medium-emphasis d-flex align-center gap-1">
                            <v-icon size="14">mdi-clock-outline</v-icon> Awaiting director approval
                        </div>
                        <v-btn
                            v-if="can_approve && !p.approval"
                            size="x-small" color="success" variant="flat" class="mt-2"
                            prepend-icon="mdi-check"
                            :loading="approving === p.quarter"
                            :disabled="!quarterHasData(p.quarter)"
                            @click="approve(p.quarter)"
                        >Approve Q{{ p.quarter }}</v-btn>
                    </div>
                    <!-- Locked: ask for a correction, or show where the request is -->
                    <div v-if="!p.open" class="mt-2">
                        <div v-if="activeRequest(p.quarter)" class="request-state" @click="scrollToRequests">
                            <v-icon size="14">mdi-file-document-edit-outline</v-icon>
                            Correction requested · {{ activeRequest(p.quarter).status_label.toLowerCase() }}
                        </div>
                        <v-btn
                            v-else-if="can_request"
                            size="x-small" color="indigo" variant="tonal" prepend-icon="mdi-lock-open-plus-outline"
                            @click="openRequest(p.quarter)"
                        >Request correction</v-btn>
                    </div>
                </div>
                <div class="period-card period-card--targets">
                    <div class="d-flex align-center justify-space-between">
                        <span class="period-name">Targets</span>
                        <v-chip size="x-small" :color="targetsState.color" variant="tonal" class="font-weight-medium">
                            <v-icon start size="12">{{ targetsState.icon }}</v-icon>{{ targetsState.label }}
                        </v-chip>
                    </div>
                    <div class="text-caption text-medium-emphasis mt-1">{{ targetsState.detail }}</div>
                    <div v-if="!targets_open" class="mt-2">
                        <div v-if="activeRequest(null)" class="request-state" @click="scrollToRequests">
                            <v-icon size="14">mdi-file-document-edit-outline</v-icon>
                            Correction requested · {{ activeRequest(null).status_label.toLowerCase() }}
                        </div>
                        <v-btn
                            v-else-if="can_request"
                            size="x-small" color="indigo" variant="tonal" prepend-icon="mdi-lock-open-plus-outline"
                            @click="openRequest(null)"
                        >Request correction</v-btn>
                    </div>
                </div>
            </div>
        </v-card>

        <!-- Correction requests for this year -->
        <v-card v-if="corrections.length" ref="requestsCard" border elevation="0" rounded="lg">
            <div class="d-flex align-center gap-2 px-4 py-3">
                <v-icon size="18" color="indigo">mdi-file-document-edit-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold">Correction requests · {{ year }}</span>
                <span class="text-caption text-medium-emphasis ml-auto">Province → Regional Director → Central Office</span>
            </div>
            <v-divider />
            <div class="pa-4 d-flex flex-column gap-3">
                <CorrectionRequestCard v-for="r in corrections" :key="r.id" :request="r">
                    <template v-if="can_request && r.status === 'returned'" #actions>
                        <v-btn size="small" color="indigo" variant="flat" prepend-icon="mdi-send" @click="openResubmit(r)">
                            Update reason &amp; resubmit
                        </v-btn>
                    </template>
                </CorrectionRequestCard>
            </div>
        </v-card>

        <!-- Reasons: asked for, never required -->
        <v-alert v-if="writableReasons && unexplained.length" type="info" variant="tonal" density="compact" icon="mdi-comment-quote-outline" class="reason-banner">
            {{ unexplained.length }} {{ unexplained.length === 1 ? 'KPI is' : 'KPIs are' }} short of target with no reason given.
            A reason is optional. Your regional director and the central office read it beside the result, and it never changes the score.
        </v-alert>
        <div v-else-if="can_write_reasons && !reasons_open" class="text-caption text-medium-emphasis d-flex align-center gap-1 px-1">
            <v-icon size="14">mdi-lock-outline</v-icon> {{ year }} reasons are locked with the year's reporting. A correction that reopens a period reopens them too.
        </div>

        <!-- One table per category -->
        <v-card v-for="cat in kpi_categories" :key="cat.id" border elevation="0" rounded="lg">
            <div class="d-flex align-center gap-2 px-4 py-3" :style="{ background: catVisual(cat.code).bg }">
                <v-avatar :color="catVisual(cat.code).color" size="30" rounded="md">
                    <v-icon size="16" color="white">{{ catVisual(cat.code).icon }}</v-icon>
                </v-avatar>
                <div>
                    <div class="text-subtitle-2 font-weight-bold">{{ cat.name }}</div>
                    <div class="text-caption text-medium-emphasis">
                        Weight: <strong>{{ (cat.weight * 100).toFixed(0) }}%</strong> · {{ cat.kpis.filter(k => k.is_scored).length }} scored KPIs
                    </div>
                </div>
            </div>
            <v-divider />

            <div class="table-scroll">
                <v-table density="compact" class="kpi-table">
                    <thead>
                        <tr>
                            <th class="kpi-th" style="width:28px;">#</th>
                            <th class="kpi-th">KPI</th>
                            <th class="kpi-th text-center" style="width:64px;">Weight</th>
                            <th class="kpi-th text-center" style="width:120px;">Target</th>
                            <th v-for="q in QUARTERS" :key="q" class="kpi-th text-center" style="width:104px;">
                                Q{{ q }} <v-icon v-if="!periodFor(q)?.open" size="11">mdi-lock-outline</v-icon>
                            </th>
                            <th class="kpi-th text-center" style="width:120px;">Annual</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(kpi, idx) in cat.kpis" :key="kpi.id" class="kpi-row" :class="`kpi-row--${kpi.entry_type}`">
                            <td class="text-caption text-medium-emphasis text-center">{{ idx + 1 }}</td>
                            <td class="text-body-2 py-2" style="line-height:1.4;">
                                <div class="d-flex align-center gap-2 flex-wrap">
                                    <span>{{ kpi.name }}</span>
                                    <v-chip v-if="kpi.inverse_scoring" size="x-small" variant="tonal" color="orange">Inverse</v-chip>
                                    <v-chip v-if="!kpi.is_scored" size="x-small" variant="tonal" color="blue-grey">Input only</v-chip>
                                </div>
                                <div v-if="kpi.entry_type === 'derived'" class="text-caption text-medium-emphasis mt-1">
                                    Calculated from the ongoing and delinquent SETUP counts.
                                </div>
                                <div v-else-if="kpi.entry_type === 'record'" class="text-caption text-medium-emphasis mt-1">
                                    Counted from {{ kpi.module?.label ?? 'its records' }} by date.
                                    <a v-if="kpi.module && can_edit" href="#" class="module-link" @click.prevent="leave(kpi.module.url)">Manage {{ kpi.module.label.toLowerCase() }} →</a>
                                </div>
                                <div v-else-if="kpi.annual_only && !hasQuarterInput(kpi)" class="text-caption text-medium-emphasis mt-1">
                                    Reported as one annual figure. Entering quarters replaces it.
                                </div>

                                <!-- The province's reason for the result -->
                                <template v-if="kpi.is_scored">
                                    <div v-if="reasonFor(kpi)" class="reason" :class="{ 'reason--editable': writableReasons }"
                                         :title="writableReasons ? 'Edit the reason' : ''" @click="writableReasons && openReason(kpi)">
                                        <v-icon size="13" class="mt-1">mdi-comment-quote-outline</v-icon>
                                        <div>
                                            <span class="reason-text">{{ reasonFor(kpi).reason }}</span>
                                            <span class="reason-meta"> · {{ reasonFor(kpi).by ?? 'former user' }}, {{ formatDate(reasonFor(kpi).at) }}</span>
                                        </div>
                                    </div>
                                    <a v-else-if="promptFor(kpi) && writableReasons" href="#" class="reason-prompt" @click.prevent="openReason(kpi)">
                                        <v-icon size="13">mdi-comment-alert-outline</v-icon>
                                        {{ shortfallText(promptFor(kpi)) }} · add a reason
                                    </a>
                                    <div v-else-if="promptFor(kpi)" class="reason-flag">
                                        {{ shortfallText(promptFor(kpi)) }} · no reason given
                                    </div>
                                    <a v-else-if="writableReasons" href="#" class="reason-add" @click.prevent="openReason(kpi)">Add a reason</a>
                                </template>
                            </td>
                            <td class="text-caption text-medium-emphasis text-center">
                                {{ kpi.is_scored ? (kpi.weight * 100).toFixed(1) + '%' : '-' }}
                            </td>

                            <!-- Target -->
                            <td>
                                <span v-if="kpi.entry_type === 'derived'" class="cell-na">n/a</span>
                                <input
                                    v-else
                                    v-model="values[kpi.id].target"
                                    type="number" min="0" step="any"
                                    class="num-input"
                                    :class="{ 'num-input--changed': isChanged(kpi.id, 'target') }"
                                    :disabled="!targetsEditable"
                                    :title="kpi.target_raw && String(kpi.target_raw) !== String(kpi.target) ? `Entered as: ${kpi.target_raw}` : ''"
                                />
                            </td>

                            <!-- Quarters -->
                            <td v-for="q in QUARTERS" :key="q">
                                <span v-if="kpi.entry_type === 'derived'" class="cell-na">n/a</span>
                                <span v-else-if="kpi.entry_type === 'record'" class="cell-count">{{ formatNumber(kpi.quarters[q]) }}</span>
                                <input
                                    v-else
                                    v-model="values[kpi.id][q]"
                                    type="number" min="0" step="any"
                                    class="num-input"
                                    :class="{ 'num-input--changed': isChanged(kpi.id, q) }"
                                    :disabled="!isQuarterEditable(q)"
                                />
                            </td>

                            <!-- Annual (rolled up) -->
                            <td class="text-center">
                                <span v-if="kpi.entry_type === 'derived'" class="cell-na">auto</span>
                                <template v-else>
                                    <div class="annual-value">{{ formatNumber(annualFor(kpi)) }}</div>
                                    <div class="annual-rule">{{ annualCaption(kpi) }}</div>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </v-table>
            </div>
        </v-card>

        <!-- Sticky save bar -->
        <div v-if="can_edit" class="save-bar">
            <span class="text-caption text-medium-emphasis">
                <template v-if="changedCount">{{ changedCount }} unsaved {{ changedCount === 1 ? 'change' : 'changes' }}</template>
                <template v-else>No pending changes</template>
                · Locked quarters can only be changed through a correction request.
            </span>
            <v-spacer />
            <v-btn variant="text" size="small" :disabled="!changedCount || saving" @click="reset">Discard</v-btn>
            <v-btn color="indigo" size="small" :loading="saving" :disabled="!changedCount" prepend-icon="mdi-content-save" @click="save">Save Changes</v-btn>
        </div>

        <!-- Ask to reopen a locked period, or resubmit a returned request -->
        <v-dialog v-model="request.open" max-width="540" persistent>
            <v-card rounded="lg">
                <v-card-title class="d-flex align-center gap-2 pt-4 px-5">
                    <v-icon color="indigo">mdi-lock-open-plus-outline</v-icon>
                    {{ request.correction ? 'Update and resubmit' : 'Request a correction' }} · {{ request.label }}
                </v-card-title>
                <v-card-text class="px-5">
                    <div class="text-body-2 text-medium-emphasis mb-4">
                        Your regional director reviews this first and forwards it to the central office, which decides
                        whether to reopen {{ request.label }} and until when. Only that period reopens.
                    </div>
                    <v-alert v-if="request.correction?.regional?.note" type="warning" variant="tonal" density="compact" class="mb-4">
                        <strong>Returned by {{ request.correction.regional.by }}:</strong> {{ request.correction.regional.note }}
                    </v-alert>
                    <v-textarea
                        v-model="request.reason"
                        label="What needs to change, and why?"
                        placeholder="e.g. Q2 proposals were under-reported: 3 approved proposals were left out because their documents arrived after the deadline."
                        variant="outlined"
                        rows="4"
                        auto-grow
                        counter="2000"
                        :error-messages="request.errors.reason || request.errors.period || request.errors.status"
                    />
                </v-card-text>
                <v-card-actions class="px-5 pb-4">
                    <v-spacer />
                    <v-btn variant="text" :disabled="request.sending" @click="request.open = false">Cancel</v-btn>
                    <v-btn variant="flat" color="indigo" :loading="request.sending" :disabled="request.reason.trim().length < 10" @click="sendRequest">
                        {{ request.correction ? 'Resubmit' : 'Send to regional director' }}
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <!-- Write, change or remove a KPI's reason -->
        <v-dialog v-model="reason.open" max-width="560" persistent>
            <v-card v-if="reason.kpi" rounded="lg">
                <v-card-title class="d-flex align-center gap-2 pt-4 px-5">
                    <v-icon color="indigo">mdi-comment-quote-outline</v-icon>
                    <span class="text-truncate">Reason · {{ reason.kpi.name }}</span>
                </v-card-title>
                <v-card-text class="px-5">
                    <div v-if="promptFor(reason.kpi)" class="text-body-2 mb-3" style="color:#b45309;">{{ shortfallText(promptFor(reason.kpi)) }}.</div>
                    <v-textarea
                        v-model="reason.text"
                        label="What explains this result?"
                        placeholder="e.g. Two proposals moved to Q3 because the LGU counterpart funds were released late."
                        variant="outlined"
                        rows="4"
                        auto-grow
                        :counter="reason_max"
                        :error-messages="reason.errors.reason"
                    />
                    <div class="text-caption text-medium-emphasis">
                        Optional. Your regional director and the central office read it beside this KPI's {{ year }} result.
                        It never changes the score. You can update it until {{ year }} reporting closes.
                    </div>
                </v-card-text>
                <v-card-actions class="px-5 pb-4">
                    <v-btn v-if="reasonFor(reason.kpi)" variant="text" color="error" :disabled="reason.sending" @click="sendReason('')">Remove</v-btn>
                    <v-spacer />
                    <v-btn variant="text" :disabled="reason.sending" @click="reason.open = false">Cancel</v-btn>
                    <v-btn variant="flat" color="indigo" :loading="reason.sending"
                           :disabled="!reason.text.trim() || reason.text.trim() === (reasonFor(reason.kpi)?.reason ?? '') || reason.text.length > reason_max"
                           @click="sendReason(reason.text.trim())">Save reason</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-snackbar v-model="toast.show" color="success" timeout="3500" location="bottom right">{{ toast.text }}</v-snackbar>

    </div>
</template>

<script setup>
import { ref, computed, watch, reactive } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { categoryVisual } from '@/Data/kpiCategories';
import { useKpiCatalogSync } from '@/Composables/useKpiCatalogSync';
import { useActionModals } from '@/Composables/useActionModals';
import CorrectionRequestCard from '@/Components/Kpi/CorrectionRequestCard.vue';

const props = defineProps({
    province:       { type: Object,  required: true },
    director:       { type: Object,  default: null },
    year:           { type: Number,  required: true },
    years:          { type: Array,   default: () => [] },
    base_url:       { type: String,  required: true },
    kpi_categories: { type: Array,   default: () => [] },
    // [{ quarter, deadline, open, reopened_until, approval: { by, at, note } | null }]
    periods:        { type: Array,   default: () => [] },
    targets_open:   { type: Boolean, default: true },
    targets_reopened_until: { type: String, default: null },
    can_edit:       { type: Boolean, default: false },
    can_approve:    { type: Boolean, default: false },
    is_central:     { type: Boolean, default: false },
    // This year's correction requests (KpiCorrectionService::present), newest first.
    corrections:    { type: Array,   default: () => [] },
    can_request:    { type: Boolean, default: false },
    // The province's reasons for its KPI results: kpi_id → { reason, by, at }.
    // (An empty list arrives as [], so these are read by key either way.)
    reasons:           { type: [Object, Array], default: () => ({}) },
    // KPIs short of target, which ask for a reason: kpi_id → { status, pct,
    // rate, expected_pct, through } (KpiInsightService::shortfalls).
    reason_prompts:    { type: [Object, Array], default: () => ({}) },
    reasons_open:      { type: Boolean, default: false },
    can_write_reasons: { type: Boolean, default: false },
    reason_max:        { type: Number,  default: 1000 },
});

const QUARTERS = [1, 2, 3, 4];
const allKpis = computed(() => props.kpi_categories.flatMap(c => c.kpis));

// ── Editable state ────────────────────────────────────────────────────────
// kpi_id → { target, 1, 2, 3, 4 } as input strings, so an emptied box is ''.
const toInput = (v) => (v === null || v === undefined ? '' : String(v));
const snapshot = () => Object.fromEntries(allKpis.value.map(k => [k.id, {
    target: toInput(k.target),
    ...Object.fromEntries(QUARTERS.map(q => [q, toInput(k.quarters?.[q])])),
}]));

const initial = ref(snapshot());
const values  = ref(snapshot());

// Fresh props after a save or a year switch become the new baseline.
watch(() => props.kpi_categories, () => {
    initial.value = snapshot();
    values.value  = snapshot();
});

const same = (a, b) => (a === '' || a === null ? '' : Number(a)) === (b === '' || b === null ? '' : Number(b));
const isChanged = (kpiId, field) => !same(values.value[kpiId]?.[field], initial.value[kpiId]?.[field]);
const changedCount = computed(() =>
    allKpis.value.reduce((n, k) => n + ['target', ...QUARTERS].filter(f => isChanged(k.id, f)).length, 0)
);

const periodFor = (q) => props.periods.find(p => p.quarter === q);
const isQuarterEditable = (q) => props.can_edit && !!periodFor(q)?.open;
const targetsEditable = computed(() => props.can_edit && props.targets_open);

// ── Annual roll-up preview (mirrors KpiEntryService::combine) ─────────────
const RULE_LABELS = { sum: 'sum of quarters', latest: 'latest quarter', average: 'average of quarters' };

const hasQuarterInput = (kpi) => QUARTERS.some(q => values.value[kpi.id]?.[q] !== '');

const combine = (nums, rule) => {
    const present = nums.filter(v => v !== null);
    if (!present.length) return null;
    if (rule === 'latest')  return present[present.length - 1];
    if (rule === 'average') return present.reduce((a, b) => a + b, 0) / present.length;
    return present.reduce((a, b) => a + b, 0);
};

const annualFor = (kpi) => {
    if (kpi.entry_type === 'record') return kpi.annual;
    if (kpi.annual_only && !hasQuarterInput(kpi)) return kpi.annual;
    const nums = QUARTERS.map(q => (values.value[kpi.id][q] === '' ? null : Number(values.value[kpi.id][q])));
    return combine(nums, kpi.rollup_rule);
};
const annualCaption = (kpi) => (kpi.annual_only && !hasQuarterInput(kpi) ? 'annual figure' : RULE_LABELS[kpi.rollup_rule] ?? RULE_LABELS.sum);

const formatNumber = (v) => {
    if (v === null || v === undefined || v === '') return '—';
    const n = Number(v);
    return Number.isNaN(n) ? String(v) : n.toLocaleString(undefined, { maximumFractionDigits: 2 });
};

// ── Period display ───────────────────────────────────────────────────────
// Date-only values ("2026-03-31") are read as local dates, not UTC midnight.
const formatDate = (s) => new Date(s.length === 10 ? `${s}T00:00:00` : s.replace(' ', 'T'))
    .toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });

const periodState = (p) => {
    if (p.reopened_until) return { label: 'Reopened', color: 'warning', icon: 'mdi-lock-open-alert-outline', detail: `Correction approved · open until ${formatDate(p.reopened_until)}` };
    if (!p.open)          return { label: 'Locked',   color: 'blue-grey', icon: 'mdi-lock-outline', detail: `Deadline passed ${formatDate(p.deadline)}` };
    if (p.deadline)       return { label: 'Open',     color: 'success', icon: 'mdi-lock-open-variant-outline', detail: `Due ${formatDate(p.deadline)}` };
    return { label: 'Open', color: 'success', icon: 'mdi-lock-open-variant-outline', detail: 'No deadline set yet' };
};

const targetsState = computed(() => {
    if (props.targets_reopened_until) return { label: 'Reopened', color: 'warning', icon: 'mdi-lock-open-alert-outline', detail: `Correction approved · open until ${formatDate(props.targets_reopened_until)}` };
    if (!props.targets_open)          return { label: 'Locked',   color: 'blue-grey', icon: 'mdi-lock-outline', detail: 'Closed with the Q4 deadline.' };
    return { label: 'Open', color: 'success', icon: 'mdi-lock-open-variant-outline', detail: 'Annual targets close with the Q4 deadline.' };
});

const quarterHasData = (q) => allKpis.value.some(k => k.quarters?.[q] !== null && k.quarters?.[q] !== undefined);

// ── Correction requests ──────────────────────────────────────────────────
// A locked period can only change through a request: province → regional
// director → central office. quarter null = the year's targets.
const IN_PROGRESS = ['pending_regional', 'pending_central', 'returned'];
const activeRequest = (quarter) => props.corrections.find(c => c.quarter === quarter && IN_PROGRESS.includes(c.status)) ?? null;

const requestsCard = ref(null);
const scrollToRequests = () => requestsCard.value?.$el?.scrollIntoView({ behavior: 'smooth', block: 'start' });

const request = reactive({ open: false, quarter: null, label: '', correction: null, reason: '', errors: {}, sending: false });
const toast   = reactive({ show: false, text: '' });

const periodLabel = (quarter) => (quarter ? `Q${quarter} ${props.year}` : `${props.year} targets`);

const openRequest = (quarter) => {
    Object.assign(request, { open: true, quarter, label: periodLabel(quarter), correction: null, reason: '', errors: {}, sending: false });
};
const openResubmit = (correction) => {
    Object.assign(request, { open: true, quarter: correction.quarter, label: correction.period, correction, reason: correction.reason, errors: {}, sending: false });
};

const sendRequest = () => {
    const resubmitting = !!request.correction;
    const options = {
        preserveScroll: true,
        onStart:   () => { request.sending = true; },
        onFinish:  () => { request.sending = false; },
        onError:   (errors) => { request.errors = errors; },
        onSuccess: () => {
            request.open = false;
            Object.assign(toast, { show: true, text: resubmitting
                ? `Resubmitted the request for ${request.label}.`
                : `Request for ${request.label} sent to your regional director.` });
        },
    };
    if (resubmitting) {
        router.patch(`/kpi-corrections/${request.correction.id}/resubmit`, { reason: request.reason.trim() }, options);
    } else {
        router.post('/kpi-corrections', { year: props.year, quarter: request.quarter, reason: request.reason.trim() }, options);
    }
};

// ── Reasons ──────────────────────────────────────────────────────────────
// The province explains a KPI's result in its own words. Asked for when a KPI
// falls short, never required, and saved on its own: it refreshes only the
// reasons, so unsaved figures in the table stay put.
const writableReasons = computed(() => props.can_write_reasons && props.reasons_open);
const reasonFor = (kpi) => props.reasons?.[kpi.id] ?? null;
const promptFor = (kpi) => props.reason_prompts?.[kpi.id] ?? null;
const unexplained = computed(() => allKpis.value.filter(k => k.is_scored && promptFor(k) && !reasonFor(k)));

const pct1 = (v) => `${Number(v).toLocaleString(undefined, { maximumFractionDigits: 1 })}%`;
const shortfallText = (p) => ({
    behind:     p.through >= 4
                    ? `Below target: ${pct1(p.pct)} of it`
                    : `Behind pace: ${pct1(p.pct)} of target, ${pct1(p.expected_pct)} expected by Q${p.through}`,
    below:      `Below target: ${pct1(p.pct)} of it`,
    above:      `Above target: ${pct1(p.pct)} of it, where lower is better`,
    delinquent: `${pct1(p.rate)} of ongoing SETUP projects are delinquent`,
}[p.status] ?? 'Short of target');

const reason = reactive({ open: false, kpi: null, text: '', errors: {}, sending: false });

const openReason = (kpi) => {
    Object.assign(reason, { open: true, kpi, text: reasonFor(kpi)?.reason ?? '', errors: {}, sending: false });
};

// '' removes the reason.
const sendReason = (text) => {
    const name = reason.kpi.name;
    router.put(`/provincial-kpi/${props.year}/reasons/${reason.kpi.id}`, { reason: text }, {
        only:           ['reasons'],
        preserveScroll: true,
        preserveState:  true,
        onStart:   () => { reason.sending = true; },
        onFinish:  () => { reason.sending = false; },
        onError:   (errors) => { reason.errors = errors; },
        onSuccess: () => {
            reason.open = false;
            Object.assign(toast, { show: true, text: text ? `Reason saved for ${name}.` : `Reason removed for ${name}.` });
        },
    });
};

// ── Actions ──────────────────────────────────────────────────────────────
const saving    = ref(false);
const approving = ref(null);
const modals    = useActionModals();

// Sends only what changed, and only for periods that are open.
const save = async () => {
    const n = changedCount.value;
    const ok = await modals.confirm({
        title:       'Save KPI figures?',
        message:     `Save ${n} ${n === 1 ? 'change' : 'changes'} to ${props.province.name}'s ${props.year} KPI figures?`
                   + (props.can_edit ? '\nAny change to an approved quarter clears its approval.' : ''),
        confirmText: 'Save',
        color:       'indigo',
        icon:        'mdi-content-save-outline',
    });
    if (!ok) return;

    const targets  = {};
    const quarters = {};
    for (const k of allKpis.value) {
        if (k.entry_type === 'derived') continue;
        // Record-backed KPIs take a target; their quarters come from the records.
        if (targetsEditable.value && isChanged(k.id, 'target')) targets[k.id] = values.value[k.id].target === '' ? null : values.value[k.id].target;
        if (k.entry_type !== 'entry') continue;
        for (const q of QUARTERS) {
            if (!isQuarterEditable(q) || !isChanged(k.id, q)) continue;
            (quarters[q] ??= {})[k.id] = values.value[k.id][q] === '' ? null : values.value[k.id][q];
        }
    }
    router.put(`${props.base_url}/${props.year}`, { targets, quarters }, {
        preserveScroll: true,
        // Keep this page (and its dialogs) — fresh props reset the baseline via the watcher.
        preserveState:  true,
        onStart:   () => { saving.value = true; },
        onSuccess: () => modals.success('Saved', `${props.province.name}'s ${props.year} KPI figures were saved.`),
        onError:   (errors) => modals.error('Could not save', errors, 'Nothing was saved. Fix the following and try again:'),
        onFinish:  () => { saving.value = false; },
    });
};

const reset = async () => {
    const ok = await modals.confirm({
        title: 'Discard changes?', message: 'Your unsaved changes will be lost.',
        confirmText: 'Discard', color: 'error', icon: 'mdi-undo-variant',
    });
    if (ok) values.value = JSON.parse(JSON.stringify(initial.value));
};

const approve = async (q) => {
    const ok = await modals.confirm({
        title:       `Approve Q${q} ${props.year}?`,
        message:     `Approve Q${q} ${props.year} figures for ${props.province.name}? Any later change to this quarter clears the approval.`,
        confirmText: 'Approve',
        color:       'success',
        icon:        'mdi-check-decagram-outline',
    });
    if (!ok) return;
    router.post(`/provincial-kpi/${props.year}/quarters/${q}/approve`, {}, {
        preserveScroll: true,
        preserveState:  true,
        onStart:   () => { approving.value = q; },
        onSuccess: () => modals.success('Approved', `Q${q} ${props.year} figures for ${props.province.name} are approved.`),
        onError:   (errors) => modals.error('Could not approve', errors),
        onFinish:  () => { approving.value = null; },
    });
};

const leave = async (url) => {
    if (changedCount.value) {
        const ok = await modals.confirm({
            title: 'Leave without saving?', message: 'You have unsaved changes. Leave this page and discard them?',
            confirmText: 'Leave', color: 'error', icon: 'mdi-exit-to-app',
        });
        if (!ok) return;
    }
    router.visit(url);
};
const changeYear = (yr) => { if (yr !== props.year) leave(`${props.base_url}/${yr}`); };

// ── Visuals ──────────────────────────────────────────────────────────────
const tierColor = (t) => ({ micro: 'blue-grey', small: 'teal', medium: 'indigo', large: 'deep-purple' }[t] ?? 'grey');
const catVisual = (code) => categoryVisual(code, Math.max(0, props.kpi_categories.findIndex(c => c.code === code)));

// A catalog edit (names, weights, roll-up rules) refreshes the matrix — but
// never over unsaved local entries.
useKpiCatalogSync(['province', 'kpi_categories'], { canReload: () => !changedCount.value });
</script>

<style scoped>
.filter-label { font-size: 11px; font-weight: 600; color: var(--tx-64748b); letter-spacing: 0.02em; text-transform: uppercase; }
.segmented { display: inline-flex; gap: 2px; padding: 3px; background: var(--bg-f1f5f9); border-radius: 9px; border: 1px solid var(--bd-e2e8f0); flex-wrap: wrap; }
.segmented-btn { appearance: none; border: none; background: transparent; color: var(--tx-64748b); font-size: 12px; font-weight: 500; padding: 5px 12px; border-radius: 6px; cursor: pointer; font-family: inherit; }
.segmented-btn:hover:not(.active) { color: var(--tx-0f172a); background: rgba(var(--surface-rgb), 0.6); }
.segmented-btn.active { background: var(--bg-fff); color: var(--tx-0f172a); font-weight: 600; box-shadow: 0 1px 2px rgba(0,0,0,0.06); }

.period-strip { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 10px; padding: 12px 16px; background: var(--bg-f8fafc); }
.period-card { background: var(--bg-fff); border: 1px solid var(--bd-e2e8f0); border-radius: 8px; padding: 10px 12px; }
.period-card--targets { background: var(--bg-fafaff); }
.period-name { font-weight: 700; font-size: 15px; color: var(--tx-0f172a); }
.request-state { display: flex; align-items: center; gap: 4px; font-size: 12px; color: #b45309; cursor: pointer; }
.request-state:hover { text-decoration: underline; }

.table-scroll { overflow-x: auto; }
.kpi-th { font-size: 0.65rem !important; font-weight: 700 !important; text-transform: uppercase; letter-spacing: 0.05em; color: rgba(var(--v-theme-on-surface), 0.5) !important; background: rgba(var(--v-theme-surface-variant), 0.4) !important; padding: 8px 10px !important; white-space: nowrap; }
.kpi-row td { padding: 6px 8px !important; border-bottom: 1px solid rgba(var(--v-border-color), 0.4) !important; vertical-align: middle; }
.kpi-row--derived { background: var(--bg-fafbfc); }
.kpi-row--record  { background: #f0fdfa; }

.num-input { width: 100%; min-width: 80px; height: 30px; padding: 4px 8px; border: 1px solid var(--bd-cbd5e1); border-radius: 6px; background: var(--bg-fff); font-family: inherit; font-size: 13px; text-align: right; }
.num-input:focus { outline: 2px solid #6366f1; outline-offset: -1px; border-color: #6366f1; }
.num-input:disabled { background: var(--bg-f1f5f9); color: var(--tx-64748b); border-color: var(--bd-e2e8f0); cursor: not-allowed; }
.num-input--changed { border-color: #f59e0b; background: #fffbeb; }
.cell-na    { display: block; text-align: center; font-size: 12px; color: var(--tx-94a3b8); }
.cell-count { display: block; text-align: right; padding-right: 8px; font-size: 13px; font-weight: 600; color: #0f766e; }
.annual-value { font-weight: 700; font-size: 14px; color: var(--tx-0f172a); }
.annual-rule  { font-size: 11px; color: var(--tx-94a3b8); line-height: 1.1; }
.module-link { color: #0d9488; font-weight: 600; text-decoration: none; margin-left: 4px; }
.module-link:hover { text-decoration: underline; }

.reason { display: flex; gap: 6px; margin-top: 6px; padding: 6px 8px; border-left: 3px solid #6366f1; background: var(--bg-f8fafc); border-radius: 0 6px 6px 0; font-size: 12px; color: var(--tx-0f172a); }
.reason--editable { cursor: pointer; }
.reason--editable:hover { background: var(--bg-eef2ff); }
.reason-text { white-space: pre-line; }
.reason-meta { color: var(--tx-94a3b8); }
.reason-prompt { display: inline-flex; align-items: center; gap: 4px; margin-top: 4px; font-size: 12px; font-weight: 600; color: #b45309; text-decoration: none; }
.reason-prompt:hover { text-decoration: underline; }
.reason-flag { margin-top: 4px; font-size: 12px; color: #b45309; }
.reason-add { display: inline-block; margin-top: 2px; font-size: 11px; color: var(--tx-94a3b8); text-decoration: none; }
.reason-add:hover { color: #4f46e5; text-decoration: underline; }
.reason-banner { font-size: 13px; }

.save-bar { position: sticky; bottom: 0; display: flex; align-items: center; gap: 12px; padding: 10px 16px; background: rgba(var(--surface-rgb), 0.97); border: 1px solid var(--bd-e2e8f0); border-radius: 8px; box-shadow: 0 -2px 12px rgba(0,0,0,0.04); z-index: 5; margin-top: 8px; }
</style>
