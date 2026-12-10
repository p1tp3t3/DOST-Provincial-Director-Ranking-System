<template>
    <Head title="Province Classification" />
    <div class="d-flex flex-column gap-3">

        <v-card border elevation="0" rounded="lg">
            <div class="d-flex align-center gap-2 px-4 pt-3 pb-1 flex-wrap">
                <v-icon size="18" color="indigo">mdi-view-column</v-icon>
                <span class="text-body-1 font-weight-bold">Province Classification</span>
                <v-chip size="x-small" color="indigo" variant="tonal">Super Admin</v-chip>
                <v-spacer />
                <v-chip v-if="inUse" size="small" variant="tonal" color="amber-darken-2" prepend-icon="mdi-check-decagram-outline">
                    In use: {{ inUse.label }}
                </v-chip>
                <v-btn size="small" variant="outlined" color="blue-grey" prepend-icon="mdi-history" @click="versionsOpen = true">Versions</v-btn>
            </div>
            <div class="px-4 pb-3 text-body-2 text-medium-emphasis">
                Each province is ranked only against provinces in the same classification. Moving a province changes its
                rankings from the year you choose; earlier years keep the classification they were ranked under.
            </div>
            <v-divider />
            <div class="d-flex align-center gap-3 px-4 py-3 flex-wrap">
                <v-select
                    :model-value="year" :items="yearItems" label="Classification in"
                    density="compact" variant="outlined" hide-details style="max-width:220px;"
                    @update:model-value="showYear"
                />
                <v-text-field
                    v-model="search" placeholder="Search province or region…"
                    variant="solo-filled" density="compact" hide-details clearable
                    prepend-inner-icon="mdi-magnify" style="max-width:300px;"
                />
            </div>
        </v-card>

        <v-row dense>
            <v-col v-for="t in tiers" :key="t" cols="12" sm="6" lg="3">
                <v-card border elevation="0" rounded="lg" class="tier-col">
                    <div class="d-flex align-center gap-2 px-3 py-2 tier-head" :class="`tier-head--${t}`">
                        <span class="font-weight-bold">{{ tierLabel(t) }}</span>
                        <v-chip size="x-small" :color="TIER_COLORS[t]" variant="flat" class="ml-auto">{{ byTier[t].length }}</v-chip>
                    </div>
                    <v-divider />
                    <div class="tier-list">
                        <div v-for="p in shown(t)" :key="p.id" class="province-row">
                            <div class="flex-grow-1 min-w-0">
                                <div class="text-body-2 font-weight-medium text-truncate">{{ p.name }}</div>
                                <div class="text-caption text-medium-emphasis">
                                    {{ p.region || 'No region' }}
                                    <template v-if="movedIn(p)"> · here since {{ movedIn(p) }}</template>
                                </div>
                                <div v-if="nextMove(p)" class="text-caption text-deep-orange-darken-1">
                                    {{ tierLabel(nextMove(p).tier) }} from {{ nextMove(p).from }}
                                </div>
                            </div>
                            <v-btn size="x-small" variant="tonal" color="indigo" prepend-icon="mdi-swap-horizontal" @click="openMove(p)">Move</v-btn>
                        </div>
                        <div v-if="!shown(t).length" class="text-center text-caption text-disabled py-6">
                            {{ search ? 'No match' : 'No provinces' }}
                        </div>
                    </div>
                </v-card>
            </v-col>
        </v-row>

        <v-card v-if="recent.length" border elevation="0" rounded="lg">
            <div class="d-flex align-center gap-2 px-4 pt-3 pb-2">
                <v-icon size="18" color="indigo">mdi-history</v-icon>
                <span class="text-body-1 font-weight-bold">Recent moves</span>
            </div>
            <v-divider />
            <div v-for="(m, i) in recent" :key="i" class="px-4 py-2 recent-row">
                <div class="text-body-2">
                    <strong>{{ m.province }}</strong> to
                    <v-chip size="x-small" :color="TIER_COLORS[m.tier]" variant="tonal" class="font-weight-medium">{{ tierLabel(m.tier) }}</v-chip>
                    from {{ m.from }} on
                </div>
                <div class="text-caption text-medium-emphasis">
                    {{ [m.by, m.at && formatDate(m.at)].filter(Boolean).join(' · ') }}<template v-if="m.note"> · “{{ m.note }}”</template>
                </div>
            </div>
        </v-card>
    </div>

    <!-- Move a province -->
    <v-dialog v-model="dialog.open" max-width="640" scrollable>
        <v-card v-if="dialog.province" rounded="lg">
            <v-card-title class="d-flex align-center gap-2 pt-4">
                <v-icon color="indigo" size="20">mdi-swap-horizontal</v-icon>
                Move {{ dialog.province.name }}
            </v-card-title>
            <v-card-subtitle class="pb-2">{{ dialog.province.region }}</v-card-subtitle>
            <v-divider />

            <v-card-text class="d-flex flex-column gap-4">
                <div>
                    <div class="section-label mb-1">Classification so far</div>
                    <div v-for="(period, i) in dialog.province.periods" :key="i" class="d-flex align-start gap-2 py-1">
                        <v-chip size="x-small" :color="TIER_COLORS[period.tier]" variant="tonal" class="font-weight-medium mt-0" style="min-width:64px;">{{ tierLabel(period.tier) }}</v-chip>
                        <div class="text-body-2">
                            {{ periodText(period) }}
                            <div v-if="period.by || period.note" class="text-caption text-medium-emphasis">
                                {{ [period.by, period.at && formatDate(period.at)].filter(Boolean).join(' · ') }}<template v-if="period.note"> · “{{ period.note }}”</template>
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="section-label mb-1">Move to</div>
                    <v-btn-toggle v-model="form.tier" mandatory density="comfortable" variant="outlined" divided class="tier-toggle">
                        <v-btn v-for="t in tiers" :key="t" :value="t" :color="TIER_COLORS[t]" class="text-none">{{ tierLabel(t) }}</v-btn>
                    </v-btn-toggle>
                </div>

                <v-select
                    v-model="form.from_year" :items="yearItems" label="Starting in"
                    density="compact" variant="outlined"
                    hint="This year and every later one. Earlier years keep their classification." persistent-hint
                />

                <v-textarea
                    v-model="form.note" label="Reason (optional)" rows="2" auto-grow
                    density="compact" variant="outlined" counter="500" maxlength="500"
                    hint="Shown in the province's classification history." persistent-hint
                />

                <!-- What the move would change -->
                <div>
                    <div class="section-label mb-1">What changes</div>
                    <div v-if="preview.loading" class="d-flex align-center gap-2 text-body-2 text-medium-emphasis py-2">
                        <v-progress-circular indeterminate size="16" width="2" color="indigo" /> Working out the rankings…
                    </div>
                    <v-alert v-else-if="preview.error" type="error" variant="tonal" density="compact">{{ preview.error }}</v-alert>
                    <template v-else-if="preview.data">
                        <v-alert v-if="nothingChanges" type="info" variant="tonal" density="compact">
                            {{ dialog.province.name }} is already {{ tierLabel(form.tier) }} from {{ form.from_year }} on. Nothing would change.
                        </v-alert>
                        <template v-else>
                            <v-alert v-for="r in preview.data.replaces" :key="r.from" type="warning" variant="tonal" density="compact" class="mb-2">
                                This replaces the later move to {{ tierLabel(r.tier) }} from {{ r.from }}.
                            </v-alert>
                            <div v-for="y in preview.data.years" :key="y.year" class="impact-row">
                                <div class="d-flex align-center gap-2">
                                    <strong>{{ y.year }}</strong>
                                    <v-chip size="x-small" :color="y.released ? 'success' : 'blue-grey'" variant="tonal">{{ y.released ? 'Official result' : 'In progress' }}</v-chip>
                                </div>
                                <div v-if="y.unchanged" class="text-body-2 text-medium-emphasis">Already {{ tierLabel(form.tier) }}: no change.</div>
                                <div v-else-if="!y.released" class="text-body-2">
                                    Moves from {{ tierLabel(y.was) }} to {{ tierLabel(form.tier) }}. No ranks are shown until {{ y.year }} is released.
                                </div>
                                <template v-else>
                                    <div class="text-body-2">
                                        {{ standingText(y.before) }} <v-icon size="14">mdi-arrow-right</v-icon> {{ standingText(y.after) }}
                                    </div>
                                    <div class="text-caption text-medium-emphasis">
                                        {{ y.others_moved }} other province{{ y.others_moved === 1 ? '' : 's' }} change rank or group.
                                        {{ sizesText(y) }}
                                    </div>
                                    <div v-for="w in groupWarnings(y)" :key="w" class="text-caption text-deep-orange-darken-2">{{ w }}</div>
                                </template>
                            </div>
                        </template>
                    </template>
                </div>

                <v-checkbox
                    v-if="changedReleased.length && !nothingChanges"
                    v-model="form.ack" density="compact" hide-details color="deep-orange"
                    :label="`I understand this changes the official ${joinYears(changedReleased)} results that provinces have already seen.`"
                />
            </v-card-text>

            <v-divider />
            <v-card-actions class="px-4 py-3">
                <v-spacer />
                <v-btn variant="text" @click="dialog.open = false">Cancel</v-btn>
                <v-btn color="indigo" variant="flat" :loading="saving" :disabled="!canSave" prepend-icon="mdi-check" @click="save">
                    Move to {{ tierLabel(form.tier) }}
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>

    <!-- Versions (saved classifications) -->
    <v-dialog v-model="versionsOpen" max-width="720" scrollable>
        <v-card rounded="lg">
            <v-card-title class="text-subtitle-1 font-weight-bold d-flex align-center gap-2">
                <v-icon size="20" color="blue-grey">mdi-history</v-icon>
                Classification Versions
            </v-card-title>
            <v-divider />

            <v-card-text style="max-height:65vh;">
                <v-alert type="info" variant="tonal" density="compact" class="mb-4 text-caption">
                    A version saves which classification every province is in now. Restoring one moves the provinces
                    that differ, from the year you choose; earlier years keep the classification they were ranked under.
                    Entered figures are never changed.
                </v-alert>

                <div class="d-flex align-center gap-2 mb-4">
                    <v-text-field
                        v-model="newVersion.label" label="Name this version" placeholder="e.g. Before the 2026 review"
                        density="compact" variant="outlined" hide-details maxlength="120"
                    />
                    <v-btn color="indigo" variant="flat" size="small" prepend-icon="mdi-content-save-outline"
                           :loading="newVersion.saving" :disabled="!newVersion.label.trim()" @click="saveVersion">Save current</v-btn>
                </div>

                <v-divider class="mb-3" />

                <v-card v-for="v in versions" :key="v.id" border elevation="0" rounded="lg" class="mb-2">
                    <div class="d-flex align-center gap-3 px-3 py-2 flex-wrap">
                        <v-icon size="18" :color="v.is_baseline ? 'amber-darken-2' : 'blue-grey'">
                            {{ v.is_baseline ? 'mdi-shield-star-outline' : 'mdi-content-save-outline' }}
                        </v-icon>
                        <div class="flex-grow-1" style="min-width:220px;">
                            <div class="text-body-2 font-weight-bold d-flex align-center gap-2 flex-wrap">
                                {{ v.label }}
                                <v-chip v-if="v.is_baseline" size="x-small" color="amber-darken-2" variant="tonal">Default</v-chip>
                                <v-chip v-if="isInUse(v)" size="x-small" color="success" variant="tonal">In use</v-chip>
                                <span v-else class="text-caption text-deep-orange-darken-1 font-weight-regular">{{ differsText(v) }}</span>
                            </div>
                            <div class="text-caption text-medium-emphasis">
                                {{ tiers.map(t => `${v.counts[t]} ${tierLabel(t)}`).join(' · ') }}
                                <template v-if="v.created_at"> · {{ formatDate(v.created_at) }}</template>
                                <template v-if="v.created_by"> · by {{ v.created_by }}</template>
                            </div>
                            <div v-if="v.note" class="text-caption text-medium-emphasis mt-1">{{ v.note }}</div>
                        </div>
                        <v-btn size="small" variant="tonal" color="indigo" prepend-icon="mdi-restore" @click="openRestore(v)">Restore</v-btn>
                        <v-tooltip location="top" :text="v.is_baseline ? 'The default classification can\'t be deleted' : 'Delete this version'">
                            <template #activator="{ props: tip }">
                                <span v-bind="tip">
                                    <v-btn icon size="x-small" variant="text" color="error" :disabled="v.is_baseline" @click="deleteVersion(v)">
                                        <v-icon size="16">mdi-trash-can-outline</v-icon>
                                    </v-btn>
                                </span>
                            </template>
                        </v-tooltip>
                    </div>
                </v-card>
            </v-card-text>

            <v-divider />
            <v-card-actions class="px-4 py-3">
                <v-spacer />
                <v-btn variant="text" size="small" @click="versionsOpen = false">Close</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>

    <!-- Restore a version -->
    <v-dialog v-model="restore.open" max-width="640" scrollable>
        <v-card v-if="restore.version" rounded="lg">
            <v-card-title class="d-flex align-center gap-2 pt-4">
                <v-icon color="indigo" size="20">mdi-restore</v-icon>
                Restore “{{ restore.version.label }}”
            </v-card-title>
            <v-divider />

            <v-card-text class="d-flex flex-column gap-4">
                <v-select
                    v-model="restore.from_year" :items="yearItems" label="Starting in"
                    density="compact" variant="outlined"
                    hint="This year and every later one. Earlier years keep their classification." persistent-hint
                />

                <div>
                    <div class="section-label mb-1">What changes</div>
                    <div v-if="restore.loading" class="d-flex align-center gap-2 text-body-2 text-medium-emphasis py-2">
                        <v-progress-circular indeterminate size="16" width="2" color="indigo" /> Working out the rankings…
                    </div>
                    <v-alert v-else-if="restore.error" type="error" variant="tonal" density="compact">{{ restore.error }}</v-alert>
                    <template v-else-if="restore.data">
                        <v-alert v-if="!restore.data.moves.length" type="info" variant="tonal" density="compact">
                            Every province is already as in this version from {{ restore.from_year }} on. Nothing would change.
                        </v-alert>
                        <template v-else>
                            <div class="text-body-2 mb-1">
                                {{ restore.data.moves.length }} province{{ restore.data.moves.length === 1 ? '' : 's' }} move:
                            </div>
                            <div class="moves-list mb-3">
                                <div v-for="m in restore.data.moves" :key="m.province" class="d-flex align-center gap-2 py-1">
                                    <span class="text-body-2 flex-grow-1">{{ m.province }}</span>
                                    <template v-if="m.was !== m.tier">
                                        <v-chip size="x-small" :color="TIER_COLORS[m.was]" variant="tonal">{{ tierLabel(m.was) }}</v-chip>
                                        <v-icon size="14">mdi-arrow-right</v-icon>
                                    </template>
                                    <v-chip size="x-small" :color="TIER_COLORS[m.tier]" variant="flat">{{ tierLabel(m.tier) }}</v-chip>
                                    <span v-if="m.was === m.tier" class="text-caption text-medium-emphasis">later move undone</span>
                                </div>
                            </div>
                            <div v-for="y in restore.data.years" :key="y.year" class="impact-row">
                                <div class="d-flex align-center gap-2">
                                    <strong>{{ y.year }}</strong>
                                    <v-chip size="x-small" :color="y.released ? 'success' : 'blue-grey'" variant="tonal">{{ y.released ? 'Official result' : 'In progress' }}</v-chip>
                                </div>
                                <div v-if="!y.moving" class="text-body-2 text-medium-emphasis">No change.</div>
                                <div v-else-if="!y.released" class="text-body-2">
                                    {{ y.moving }} province{{ y.moving === 1 ? '' : 's' }} change classification. No ranks are shown until {{ y.year }} is released.
                                </div>
                                <template v-else>
                                    <div class="text-body-2">
                                        {{ y.moving }} province{{ y.moving === 1 ? '' : 's' }} change classification;
                                        {{ y.changed }} change classification, rank or group in all.
                                    </div>
                                    <div class="text-caption text-medium-emphasis">
                                        Ranked: {{ tiers.map(t => `${tierLabel(t)} ${y.sizes[t].before} → ${y.sizes[t].after}`).join(' · ') }}
                                    </div>
                                    <div v-for="w in groupWarnings(y)" :key="w" class="text-caption text-deep-orange-darken-2">{{ w }}</div>
                                </template>
                            </div>
                        </template>
                        <div v-if="restore.data.missing.length" class="text-caption text-medium-emphasis mt-2">
                            Not in this version, so they keep their classification: {{ restore.data.missing.join(', ') }}.
                        </div>
                    </template>
                </div>

                <v-checkbox
                    v-if="restoreChangedReleased.length"
                    v-model="restore.ack" density="compact" hide-details color="deep-orange"
                    :label="`I understand this changes the official ${joinYears(restoreChangedReleased)} results that provinces have already seen.`"
                />
            </v-card-text>

            <v-divider />
            <v-card-actions class="px-4 py-3">
                <v-spacer />
                <v-btn variant="text" @click="restore.open = false">Cancel</v-btn>
                <v-btn color="indigo" variant="flat" :loading="restore.saving" :disabled="!canRestore" prepend-icon="mdi-restore" @click="doRestore">
                    Restore
                </v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import { useActionModals } from '@/Composables/useActionModals';
import { useKpiCatalogSync } from '@/Composables/useKpiCatalogSync';

const props = defineProps({
    year:      { type: Number, required: true },
    years:     { type: Array,  default: () => [] },   // newest first
    released:  { type: Array,  default: () => [] },   // the years whose rankings are out
    tiers:     { type: Array,  default: () => ['micro', 'small', 'medium', 'large'] },
    // [{ id, name, region, tier (in `year`), current (going forward),
    //    periods: [{ from (null: from the start), to (null: onward), tier, by, at, note }] }]
    provinces: { type: Array,  default: () => [] },
    recent:    { type: Array,  default: () => [] },   // [{ province, tier, from, by, at, note }]
    min_for_groups: { type: Number, default: 5 },
    // Saved versions, the default first: [{ id, label, note, is_baseline,
    //   counts: { <tier>: n }, differs (provinces in another classification now),
    //   missing (provinces added since), created_by, created_at }]
    versions:  { type: Array,  default: () => [] },
});

const TIER_COLORS = { micro: 'blue-grey', small: 'teal', medium: 'indigo', large: 'deep-purple' };
const tierLabel = (t) => (t ? t.charAt(0).toUpperCase() + t.slice(1) : '');
const formatDate = (iso) => new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
const joinYears = (ys) => (ys.length < 2 ? `${ys[0] ?? ''}` : `${ys.slice(0, -1).join(', ')} and ${ys[ys.length - 1]}`);

const modals = useActionModals();

// ── Board ───────────────────────────────────────────────────────────────────
const search = ref('');

const yearItems = computed(() => props.years.map(y => ({
    value: y,
    title: `${y} · ${props.released.includes(y) ? 'official result' : 'in progress'}`,
})));

const showYear = (y) => router.get('/classifications', { year: y }, {
    preserveState: true, preserveScroll: true, only: ['year', 'provinces'],
});

const byTier = computed(() => Object.fromEntries(props.tiers.map(t => [t, props.provinces.filter(p => p.tier === t)])));

const shown = (t) => {
    const q = (search.value ?? '').trim().toLowerCase();
    return q ? byTier.value[t].filter(p => `${p.name} ${p.region ?? ''}`.toLowerCase().includes(q)) : byTier.value[t];
};

// The period the province is in for the year shown, and the next one.
const inPeriod = (period, y) => (period.from === null || period.from <= y) && (period.to === null || y <= period.to);
const movedIn  = (p) => p.periods.find(period => inPeriod(period, props.year))?.from ?? null;
const nextMove = (p) => p.periods.find(period => period.from !== null && period.from > props.year) ?? null;

const periodText = (period) => {
    if (period.from === null && period.to === null) return 'Every year so far';
    if (period.from === null) return `Up to ${period.to}`;
    if (period.to === null) return `${period.from} onward`;
    return period.from === period.to ? `${period.from}` : `${period.from}–${period.to}`;
};

// ── Move dialog ─────────────────────────────────────────────────────────────
const dialog  = reactive({ open: false, province: null });
const form    = reactive({ tier: null, from_year: null, note: '', ack: false });
const preview = reactive({ loading: false, error: null, data: null });
const saving  = ref(false);

// Another admin's move (or a KPI catalog edit) refreshes the board, unless a
// move or a restore is being set up here.
useKpiCatalogSync(['provinces', 'recent', 'versions'], { canReload: () => !dialog.open && !restore.open });

const openMove = (p) => {
    dialog.province = p;
    // Start on the next classification up (or down, for Large).
    const i = props.tiers.indexOf(p.tier);
    form.tier      = props.tiers[i < props.tiers.length - 1 ? i + 1 : i - 1];
    form.from_year = props.year;
    form.note      = '';
    form.ack       = false;
    dialog.open    = true;
};

let request = 0;
const loadPreview = async () => {
    if (!dialog.open || !dialog.province || !form.tier || !form.from_year) return;
    const mine = ++request;
    preview.loading = true;
    preview.error   = null;
    form.ack        = false;
    try {
        const { data } = await axios.get(`/classifications/${dialog.province.id}/preview`, {
            params: { tier: form.tier, from_year: form.from_year },
        });
        if (mine === request) preview.data = data;
    } catch (e) {
        if (mine === request) {
            preview.data  = null;
            preview.error = Object.values(e?.response?.data?.errors ?? {}).flat()[0]
                ?? e?.response?.data?.message ?? 'Could not work out what would change.';
        }
    } finally {
        if (mine === request) preview.loading = false;
    }
};
watch(() => [dialog.open, form.tier, form.from_year], loadPreview);

const nothingChanges = computed(() =>
    !!preview.data && preview.data.years.every(y => y.unchanged) && !preview.data.replaces.length);

const changedReleased = computed(() =>
    (preview.data?.years ?? []).filter(y => y.released && !y.unchanged).map(y => y.year));

const canSave = computed(() =>
    !!preview.data && !preview.loading && !nothingChanges.value
    && (!changedReleased.value.length || form.ack));

const standingText = (s) => {
    if (!s) return '—';
    if (s.status !== 'ranked') return `${tierLabel(s.tier)}, not ranked (${s.status === 'no_director' ? 'no director' : 'no figures'})`;
    return `#${s.rank} of ${s.tier_size} ${tierLabel(s.tier)}${s.bucket ? ` · ${s.bucket}` : ''}`;
};

const sizesText = (y) => Object.entries(y.sizes ?? {})
    .map(([t, s]) => `${tierLabel(t)}: ${s.before} → ${s.after} ranked`).join(' · ');

// Top / Average / Low groups need min_for_groups ranked provinces.
const groupWarnings = (y) => Object.entries(y.sizes ?? {}).flatMap(([t, s]) => {
    const min = y.min_for_groups ?? props.min_for_groups;
    if (s.before >= min && s.after < min) return [`${tierLabel(t)} would have ${s.after} ranked provinces in ${y.year}: too few for Top / Average / Low groups.`];
    if (s.before < min && s.after >= min) return [`${tierLabel(t)} would have enough ranked provinces in ${y.year} for Top / Average / Low groups.`];
    return [];
});

// ── Versions ────────────────────────────────────────────────────────────────
const versionsOpen = ref(false);
const newVersion   = reactive({ label: '', saving: false });

// A version matches what's in use when no province differs and none is missing.
const isInUse = (v) => v.differs === 0 && v.missing === 0;
const inUse   = computed(() => props.versions.find(isInUse) ?? null);

const differsText = (v) => [
    v.differs ? `${v.differs} province${v.differs === 1 ? '' : 's'} differ from now` : null,
    v.missing ? `${v.missing} added since` : null,
].filter(Boolean).join(' · ');

const saveVersion = async () => {
    const label = newVersion.label.trim();
    const ok = await modals.confirm({
        title: 'Save a version?', message: `Save every province's current classification as "${label}"? You can restore it later.`,
        confirmText: 'Save version', icon: 'mdi-content-save-all-outline',
    });
    if (!ok) return;

    router.post('/classifications/versions', { label }, {
        preserveScroll: true,
        preserveState:  true,
        onStart:   () => { newVersion.saving = true; },
        onSuccess: () => { newVersion.label = ''; modals.success('Version saved', `The current classification was saved as "${label}".`); },
        onError:   (errors) => modals.error('Could not save the version', errors),
        onFinish:  () => { newVersion.saving = false; },
    });
};

const deleteVersion = async (v) => {
    if (v.is_baseline) return;
    const ok = await modals.confirm({
        title: 'Delete version?', message: `Delete the saved version "${v.label}"? This can't be undone. Provinces keep their classification.`,
        confirmText: 'Delete', color: 'error', icon: 'mdi-delete-outline',
    });
    if (!ok) return;
    router.delete(`/classifications/versions/${v.id}`, {
        preserveScroll: true,
        preserveState:  true,
        onSuccess: () => modals.success('Version deleted', `"${v.label}" was deleted.`),
        onError:   (errors) => modals.error('Could not delete the version', errors),
    });
};

// Restoring: pick the first year, see what moves, then confirm.
const restore = reactive({ open: false, version: null, from_year: null, loading: false, error: null, data: null, ack: false, saving: false });

const openRestore = (v) => {
    Object.assign(restore, { version: v, from_year: props.year, data: null, error: null, ack: false, open: true });
};

let restoreRequest = 0;
const loadRestorePreview = async () => {
    if (!restore.open || !restore.version || !restore.from_year) return;
    const mine = ++restoreRequest;
    Object.assign(restore, { loading: true, error: null, ack: false });
    try {
        const { data } = await axios.get(`/classifications/versions/${restore.version.id}/preview`, {
            params: { from_year: restore.from_year },
        });
        if (mine === restoreRequest) restore.data = data;
    } catch (e) {
        if (mine === restoreRequest) {
            restore.data  = null;
            restore.error = Object.values(e?.response?.data?.errors ?? {}).flat()[0]
                ?? e?.response?.data?.message ?? 'Could not work out what would change.';
        }
    } finally {
        if (mine === restoreRequest) restore.loading = false;
    }
};
watch(() => [restore.open, restore.from_year], loadRestorePreview);

const restoreChangedReleased = computed(() =>
    (restore.data?.years ?? []).filter(y => y.released && y.moving).map(y => y.year));

const canRestore = computed(() =>
    !!restore.data && !restore.loading && restore.data.moves.length > 0
    && (!restoreChangedReleased.value.length || restore.ack));

const doRestore = () => {
    const { version, from_year } = restore;
    const count = restore.data.moves.length;
    router.post(`/classifications/versions/${version.id}/restore`, { from_year }, {
        preserveScroll: true,
        preserveState:  true,
        onStart:   () => { restore.saving = true; },
        onSuccess: () => {
            restore.open = false;
            versionsOpen.value = false;
            modals.success('Version restored',
                `"${version.label}" was restored from ${from_year} on: ${count} province${count === 1 ? '' : 's'} moved. Every ranking, dashboard and report now uses it.`);
        },
        onError:   (errors) => modals.error('Could not restore the version', errors),
        onFinish:  () => { restore.saving = false; },
    });
};

const save = () => {
    const p = dialog.province;
    const tier = form.tier;
    const from = form.from_year;
    router.put(`/classifications/${p.id}`, { tier, from_year: from, note: form.note || null }, {
        preserveScroll: true,
        preserveState:  true,
        onStart:   () => { saving.value = true; },
        onSuccess: () => {
            dialog.open = false;
            modals.success('Province moved', `${p.name} is ranked among ${tierLabel(tier)} provinces from ${from} on. Every ranking, dashboard and report now uses it.`);
        },
        onError:   (errors) => modals.error('Could not move the province', errors),
        onFinish:  () => { saving.value = false; },
    });
};
</script>

<style scoped>
.tier-col { display: flex; flex-direction: column; height: 100%; }
.tier-head { font-size: 14px; }
.tier-head--micro  { background: #eceff1; color: #455a64; }
.tier-head--small  { background: #e0f2f1; color: #00695c; }
.tier-head--medium { background: #e8eaf6; color: #283593; }
.tier-head--large  { background: #ede7f6; color: #4527a0; }
.tier-list { max-height: 62vh; overflow-y: auto; }
.province-row {
    display: flex; align-items: center; gap: 8px;
    padding: 8px 12px; border-bottom: 1px solid var(--bd-f1f5f9);
}
.province-row:last-child { border-bottom: none; }
.min-w-0 { min-width: 0; }
.recent-row { border-bottom: 1px solid var(--bd-f1f5f9); }
.recent-row:last-child { border-bottom: none; }
.section-label {
    font-size: 11px; font-weight: 600; color: var(--tx-64748b);
    letter-spacing: 0.02em; text-transform: uppercase;
}
.tier-toggle { flex-wrap: wrap; height: auto !important; }
.impact-row { padding: 8px 0; border-bottom: 1px solid var(--bd-f1f5f9); }
.impact-row:last-child { border-bottom: none; }
</style>
