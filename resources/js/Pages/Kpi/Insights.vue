<template>
    <Head title="Performance Insights" />
    <div class="d-flex flex-column gap-3">

        <!-- Header -->
        <v-card border elevation="0" rounded="lg">
            <div class="d-flex align-center justify-space-between flex-wrap gap-3 px-5 py-4">
                <div class="d-flex align-center gap-3">
                    <v-btn v-if="back_url" icon="mdi-arrow-left" variant="text" size="small" @click="router.visit(back_url)" />
                    <div>
                        <div class="text-subtitle-1 font-weight-bold">Performance insights · {{ province.name }}</div>
                        <div class="text-body-2 text-medium-emphasis">
                            <span class="text-capitalize">{{ province.category }}</span> tier<span v-if="province.region"> · {{ province.region }}</span>
                        </div>
                    </div>
                </div>
                <div class="d-flex align-center gap-3">
                    <v-chip v-if="released" color="success" variant="tonal" size="small" prepend-icon="mdi-check-decagram">Official result</v-chip>
                    <v-chip v-else color="indigo" variant="tonal" size="small" prepend-icon="mdi-progress-clock">In progress · not yet released</v-chip>
                    <v-select :model-value="year" :items="yearItems" label="Year" density="compact" variant="outlined"
                              hide-details style="width:120px;" @update:model-value="openYear" />
                </div>
            </div>
        </v-card>

        <!-- ═══ Released year ═══ -->
        <template v-if="released">
            <v-card v-if="!ranked" border elevation="0" rounded="lg" class="pa-6 d-flex align-center gap-4">
                <v-icon size="36" color="blue-grey">mdi-podium</v-icon>
                <div>
                    <div class="text-subtitle-1 font-weight-bold">{{ province.name }} isn't ranked for {{ year }}</div>
                    <div class="text-body-2 text-medium-emphasis">
                        {{ insights.standing?.status === 'no_director' ? 'The province had no provincial director assigned.' : `No KPI figures were entered for ${year}.` }}
                    </div>
                </div>
            </v-card>

            <template v-else>
                <!-- Standing -->
                <v-card border elevation="0" rounded="lg" class="overflow-hidden">
                    <div class="summary">
                        <div class="summary-block">
                            <div class="eyebrow">{{ year }} rank</div>
                            <div class="big">#{{ standing.rank }} <span>of {{ standing.tier_size }}</span></div>
                            <div class="text-body-2 text-medium-emphasis text-capitalize">{{ standing.tier }} tier<span v-if="standing.bucket"> · {{ standing.bucket }} group</span></div>
                        </div>
                        <div class="summary-block">
                            <div class="eyebrow">Score</div>
                            <div class="big">{{ fmt(standing.total_pct) }}%</div>
                            <div class="text-body-2 text-medium-emphasis">{{ standing.rating }}</div>
                        </div>
                        <div class="summary-block">
                            <div class="eyebrow">To move up</div>
                            <div v-if="standing.gap_to_next_rank" class="text-body-1 mt-2">
                                <strong class="text-indigo">+{{ fmt(standing.gap_to_next_rank.points) }} pts</strong> to reach #{{ standing.gap_to_next_rank.rank }}
                            </div>
                            <div v-else class="text-body-1 mt-2 d-flex align-center gap-1">
                                <v-icon color="amber-darken-2" size="18">mdi-trophy</v-icon> #1 in the tier
                            </div>
                        </div>
                        <div class="summary-block">
                            <div class="eyebrow">KPI ratings</div>
                            <div class="d-flex flex-wrap gap-1 mt-2">
                                <v-chip v-for="(n, label) in insights.rating_counts" :key="label" size="small" variant="tonal" :color="RATINGS[label] ?? 'blue-grey'">
                                    {{ n }} {{ label }}
                                </v-chip>
                            </div>
                        </div>
                    </div>
                </v-card>

                <!-- Closest wins -->
                <v-card border elevation="0" rounded="lg">
                    <div class="card-head">
                        <v-icon size="16" color="indigo">mdi-lightbulb-on-outline</v-icon>
                        <span>Closest wins</span>
                        <span class="text-caption text-medium-emphasis ml-2 font-weight-regular">the KPIs where the smallest push to the next rating earns the most points</span>
                    </div>
                    <v-divider />
                    <template v-if="closestWins.length">
                        <div v-for="(k, i) in closestWins" :key="k.kpi_id" class="win-row">
                            <span class="num">{{ i + 1 }}</span>
                            <div class="flex-grow-1" style="min-width:0;">
                                <div class="text-body-2 font-weight-medium">{{ k.name }}</div>
                                <div class="text-body-2 text-medium-emphasis mt-1">{{ nextText(k) }}</div>
                                <div class="d-flex align-center gap-1 mt-1">
                                    <v-chip size="x-small" variant="tonal" :color="RATINGS[k.rating]">{{ k.rating }}</v-chip>
                                    <v-icon size="14">mdi-arrow-right</v-icon>
                                    <v-chip size="x-small" variant="tonal" :color="RATINGS[k.next.rating]">{{ k.next.rating }}</v-chip>
                                </div>
                            </div>
                            <div class="win-gain">+{{ fmt(k.next.gain) }}<div class="text-caption text-medium-emphasis">pts</div></div>
                        </div>
                        <div class="win-total">
                            Together: <strong>+{{ fmt(winsTotal) }} pts</strong>.
                            <template v-if="standing.gap_to_next_rank">
                                #{{ standing.gap_to_next_rank.rank }} in the tier is {{ fmt(standing.gap_to_next_rank.points) }} pts ahead.
                            </template>
                        </div>
                    </template>
                    <div v-else class="empty-state">
                        <v-icon size="28" color="success">mdi-star-circle-outline</v-icon>
                        <div>No KPI has a next rating within reach: each is Outstanding or has nothing to measure against.</div>
                    </div>
                </v-card>

                <!-- AI recommendations -->
                <RecommendationsCard :recommendations="recommendations" :year="year" :url="`${base_url}/${year}/recommendations`" :released="released" />

                <!-- Strengths, losses, change -->
                <v-row dense>
                    <v-col cols="12" md="4">
                        <HighlightCard icon="mdi-arm-flex-outline" color="success" title="Strengths" :rows="pick('strengths')"
                                       empty="No KPI rated Very Satisfactory or better.">
                            <template #default="{ row }">{{ row.rating }} · {{ fmt(row.earned) }} of {{ fmt(row.possible) }} pts</template>
                        </HighlightCard>
                    </v-col>
                    <v-col cols="12" md="4">
                        <HighlightCard icon="mdi-bullseye-arrow" color="error" title="Most points lost" :rows="pick('losses')"
                                       empty="Every scored KPI earned full points.">
                            <template #default="{ row }">−{{ fmt(row.missed) }} of {{ fmt(row.possible) }} pts · {{ row.rating }}</template>
                        </HighlightCard>
                    </v-col>
                    <v-col cols="12" md="4">
                        <HighlightCard icon="mdi-swap-vertical" color="indigo" :title="insights.previous_year ? `Since ${insights.previous_year}` : 'Since last year'"
                                       :rows="[...pick('improved'), ...pick('declined')]"
                                       :empty="insights.previous_year ? 'No KPI changed its points.' : 'No earlier released year to compare with.'">
                            <template #default="{ row }">
                                <span :class="row.change > 0 ? 'text-success' : 'text-error'">{{ row.change > 0 ? '▲' : '▼' }} {{ fmt(Math.abs(row.change)) }} pts</span>
                                · {{ row.previous.rating }} → {{ row.rating }}
                            </template>
                        </HighlightCard>
                    </v-col>
                </v-row>

                <!-- Every KPI -->
                <v-card border elevation="0" rounded="lg">
                    <div class="card-head">
                        <v-icon size="16" color="indigo">mdi-table</v-icon>
                        <span>Every KPI, {{ year }}</span>
                    </div>
                    <v-divider />
                    <div class="table-wrap">
                        <table class="kpi-table">
                            <thead>
                                <tr>
                                    <th class="text-left">KPI</th>
                                    <th>Target</th>
                                    <th>Result</th>
                                    <th>% of target</th>
                                    <th class="text-left">Rating</th>
                                    <th>Points</th>
                                    <th v-if="insights.previous_year">vs {{ insights.previous_year }}</th>
                                    <th class="text-left">Next rating</th>
                                </tr>
                            </thead>
                            <tbody v-for="group in grouped" :key="group.code">
                                <tr class="group-row"><td :colspan="insights.previous_year ? 8 : 7">{{ group.name }}</td></tr>
                                <tr v-for="k in group.rows" :key="k.kpi_id">
                                    <td class="text-left kpi-name">
                                        <div>{{ k.name }}</div>
                                        <div v-for="(n, j) in k.notes" :key="j" class="note">{{ noteText(n, k) }}</div>
                                        <KpiReason v-if="k.reason" :reason="k.reason" />
                                    </td>
                                    <td>
                                        <template v-if="k.derived">—</template>
                                        <template v-else-if="k.target !== null">{{ num(k.target) }}</template>
                                        <span v-else-if="k.target_used !== null" class="text-medium-emphasis">median {{ num(k.target_used) }}</span>
                                        <template v-else>—</template>
                                    </td>
                                    <td>
                                        <template v-if="k.derived">{{ k.inputs.delinquent !== null ? `${num(k.inputs.delinquent)} of ${num(k.inputs.ongoing)} delinquent` : '—' }}</template>
                                        <template v-else>{{ num(k.accomplished) }}</template>
                                    </td>
                                    <td>{{ k.actual_pct === null ? '—' : `${fmt(k.actual_pct)}%` }}</td>
                                    <td class="text-left"><v-chip size="x-small" variant="tonal" :color="RATINGS[k.rating] ?? 'blue-grey'">{{ k.rating }}</v-chip></td>
                                    <td class="nowrap">{{ fmt(k.earned) }} <span class="text-medium-emphasis">/ {{ fmt(k.possible) }}</span></td>
                                    <td v-if="insights.previous_year" class="nowrap">
                                        <span v-if="k.change === null" class="text-medium-emphasis">—</span>
                                        <span v-else-if="k.change === 0" class="text-medium-emphasis">same</span>
                                        <span v-else :class="k.change > 0 ? 'text-success' : 'text-error'">{{ k.change > 0 ? '+' : '−' }}{{ fmt(Math.abs(k.change)) }}</span>
                                    </td>
                                    <td class="text-left next-cell">
                                        <template v-if="k.next">{{ nextText(k) }} <span class="text-indigo font-weight-medium nowrap">+{{ fmt(k.next.gain) }} pts</span></template>
                                        <span v-else-if="k.rating === 'Outstanding'" class="text-medium-emphasis">Top rating</span>
                                        <span v-else class="text-medium-emphasis">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="px-4 py-3 text-caption text-medium-emphasis">
                        Points are the KPI's share of the 100-point score: its weight × its rating
                        (Outstanding 1.0, Very Satisfactory 0.8, Satisfactory 0.6, Average 0.4, Unsatisfactory 0.2, Poor 0).
                        A rating band starts at {{ bandText }}.
                    </div>
                </v-card>
            </template>
        </template>

        <!-- ═══ Year in progress ═══ -->
        <template v-else>
            <v-card border elevation="0" rounded="lg" class="pa-5">
                <div class="d-flex align-start gap-4 flex-wrap">
                    <div class="flex-grow-1" style="min-width:260px;">
                        <div class="text-subtitle-2 font-weight-bold">
                            <template v-if="progress.through">Figures through Q{{ progress.through }}: the year should be {{ fmt(progress.expected_pct) }}% done</template>
                            <template v-else>{{ year }} hasn't started reporting yet</template>
                        </div>
                        <div class="text-body-2 text-medium-emphasis mt-1">
                            Ratings, points and ranks stay hidden until {{ year }} is released, so this page shows
                            progress against the province's own targets and the pace still needed.
                        </div>
                    </div>
                    <div class="d-flex gap-2">
                        <div v-for="q in quarterStates" :key="q.quarter" class="quarter" :class="`quarter--${q.state}`">
                            <div class="font-weight-bold">Q{{ q.quarter }}</div>
                            <div class="text-caption">{{ q.label }}</div>
                        </div>
                    </div>
                </div>
                <ReleaseNotice v-if="insights.release" :status="insights.release" compact class="mt-3" />
            </v-card>

            <v-row dense>
                <v-col cols="12" md="4">
                    <HighlightCard icon="mdi-run-fast" color="error" title="Furthest behind pace" :rows="pick('behind')"
                                   empty="No KPI is behind pace.">
                        <template #default="{ row }">
                            {{ fmt(row.pct) }}% of target, {{ fmt(row.pace_gap) }} points behind pace<template v-if="row.needed_per_quarter !== null"> · needs {{ num(row.needed_per_quarter) }} a quarter</template>
                        </template>
                    </HighlightCard>
                </v-col>
                <v-col cols="12" md="4">
                    <HighlightCard icon="mdi-flag-checkered" color="success" title="Target already met" :rows="pick('met')"
                                   empty="No target met yet.">
                        <template #default="{ row }">{{ num(row.so_far) }} of {{ num(row.target) }} · {{ fmt(row.pct) }}%</template>
                    </HighlightCard>
                </v-col>
                <v-col cols="12" md="4">
                    <HighlightCard icon="mdi-target" color="orange-darken-2" title="No target set" :rows="pick('no_target')"
                                   empty="Every KPI has a target.">
                        <template #default="{ row }">{{ row.so_far === null ? 'No figures yet' : `${num(row.so_far)} so far` }} · scored against the national median target if figures are reported</template>
                    </HighlightCard>
                </v-col>
            </v-row>

            <!-- AI recommendations -->
            <RecommendationsCard :recommendations="recommendations" :year="year" :url="`${base_url}/${year}/recommendations`" :released="released" />

            <v-card border elevation="0" rounded="lg">
                <div class="card-head">
                    <v-icon size="16" color="indigo">mdi-table</v-icon>
                    <span>Every KPI, {{ year }} so far</span>
                </div>
                <v-divider />
                <div class="table-wrap">
                    <table class="kpi-table">
                        <thead>
                            <tr>
                                <th class="text-left">KPI</th>
                                <th>Target</th>
                                <th v-for="q in 4" :key="q">Q{{ q }}</th>
                                <th>So far</th>
                                <th>% of target</th>
                                <th class="text-left">Status</th>
                                <th>Needed per quarter left</th>
                            </tr>
                        </thead>
                        <tbody v-for="group in grouped" :key="group.code">
                            <tr class="group-row"><td colspan="10">{{ group.name }}</td></tr>
                            <tr v-for="k in group.rows" :key="k.kpi_id">
                                <td class="text-left kpi-name">
                                    <div>{{ k.name }}</div>
                                    <div v-for="(n, j) in k.notes" :key="j" class="note">{{ noteText(n, k) }}</div>
                                    <KpiReason v-if="k.reason" :reason="k.reason" />
                                </td>
                                <template v-if="k.derived">
                                    <td>—</td>
                                    <td colspan="4" class="text-medium-emphasis">
                                        {{ k.inputs.delinquent !== null && k.inputs.ongoing ? `${num(k.inputs.delinquent)} delinquent of ${num(k.inputs.ongoing)} ongoing` : 'Needs the ongoing and delinquent SETUP counts' }}
                                    </td>
                                    <td>{{ k.rate === null ? '—' : `${fmt(k.rate)}%` }}</td>
                                    <td>—</td>
                                    <td class="text-left"><span class="text-caption text-medium-emphasis">lower is better</span></td>
                                    <td>—</td>
                                </template>
                                <template v-else>
                                    <td>{{ num(k.target) }}</td>
                                    <td v-for="q in 4" :key="q" :class="{ 'text-medium-emphasis': k.quarters[q] === null }">{{ num(k.quarters[q]) }}</td>
                                    <td class="nowrap">
                                        {{ num(k.so_far) }}
                                        <div v-if="k.rollup_rule !== 'sum'" class="text-caption text-medium-emphasis">{{ ROLLUPS[k.rollup_rule] }}</div>
                                    </td>
                                    <td>{{ k.pct === null ? '—' : `${fmt(k.pct)}%` }}</td>
                                    <td class="text-left"><v-chip size="x-small" variant="tonal" :color="STATUSES[k.status].color">{{ STATUSES[k.status].label }}</v-chip></td>
                                    <td>{{ num(k.needed_per_quarter) }}</td>
                                </template>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-4 py-3 text-caption text-medium-emphasis">
                    "On pace" means the total so far is at least the share of the target the year should have reached by the last quarter with figures.
                    KPIs taken as an average or the latest figure are compared with the target directly.
                </div>
            </v-card>
        </template>

    </div>
</template>

<script setup>
import { computed } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { useKpiCatalogSync } from '@/Composables/useKpiCatalogSync';
import ReleaseNotice from '@/Components/Dashboard/ReleaseNotice.vue';
import HighlightCard from '@/Components/Insights/HighlightCard.vue';
import KpiReason from '@/Components/Insights/KpiReason.vue';
import RecommendationsCard from '@/Components/Insights/RecommendationsCard.vue';

const props = defineProps({
    province:   { type: Object, required: true },   // { name, category, region }
    year:       { type: Number, required: true },
    years:      { type: Array,  default: () => [] },
    base_url:   { type: String, required: true },   // /insights or /insights/province/{id}
    back_url:   { type: String, default: null },
    categories: { type: Array,  default: () => [] }, // [{ code, name, weight }]
    // See KpiInsightService::forProvince. mode 'released' carries standing,
    // previous_year, kpis, highlights and rating_counts; mode 'in_progress'
    // carries progress, kpis, highlights and status_counts.
    insights:   { type: Object, required: true },
    // The year's AI recommendations: see KpiRecommendationService::present.
    recommendations: { type: Object, required: true },
});

// A catalog edit (weights, categories) changes the figures here too.
// Also when a province is moved to another classification (the header's tier).
useKpiCatalogSync(['province', 'categories', 'insights', 'recommendations']);

const RATINGS = {
    'Outstanding': 'green-darken-2', 'Very Satisfactory': 'green', 'Satisfactory': 'light-green-darken-2',
    'Average': 'amber-darken-2', 'Unsatisfactory': 'orange-darken-2', 'Poor': 'red', 'No data': 'blue-grey',
};
const STATUSES = {
    met:        { label: 'Target met',     color: 'success' },
    on_pace:    { label: 'On pace',        color: 'light-green-darken-2' },
    behind:     { label: 'Behind pace',    color: 'error' },
    below:      { label: 'Below target',   color: 'amber-darken-3' },
    above:      { label: 'Above the limit', color: 'error' },
    no_figures: { label: 'No figures yet', color: 'blue-grey' },
    no_target:  { label: 'No target set',  color: 'orange-darken-2' },
};
const ROLLUPS = { latest: 'latest quarter', average: 'average' };

const fmt = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
const num = (v) => (v === null || v === undefined ? '—' : Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 }));

const released = computed(() => props.insights.mode === 'released');
const standing = computed(() => props.insights.standing);
const ranked   = computed(() => standing.value?.status === 'ranked');
const progress = computed(() => props.insights.progress);

const yearItems = computed(() => [...new Set([...props.years, props.year])].sort((a, b) => b - a));
const openYear  = (y) => router.visit(`${props.base_url}/${y}`);

const byId = computed(() => Object.fromEntries(props.insights.kpis.map(k => [k.kpi_id, k])));
const pick = (list) => (props.insights.highlights?.[list] ?? []).map(id => byId.value[id]).filter(Boolean);

const closestWins = computed(() => pick('closest_wins'));
const winsTotal   = computed(() => closestWins.value.reduce((sum, k) => sum + k.next.gain, 0));

// KPIs under their category, in the catalog's order.
const grouped = computed(() => {
    const known = props.categories.map(c => ({ code: c.code, name: c.name, rows: props.insights.kpis.filter(k => k.category === c.code) }));
    const other = props.insights.kpis.filter(k => !props.categories.some(c => c.code === k.category));
    return [...known, ...(other.length ? [{ code: 'OTHER', name: 'Other', rows: other }] : [])].filter(g => g.rows.length);
});

// "9 → 10 (+1)", or for % Delinquent SETUP "3 → 2 delinquent of 10 (−1)".
const nextText = (k) => {
    const n = k.next;
    if (k.derived) return `Bring delinquent projects from ${num(k.inputs.delinquent)} down to ${num(n.goal)} of ${num(k.inputs.ongoing)} (−${num(n.change)}) for ${n.rating}.`;
    const from = num(k.accomplished);
    return n.direction === 'down'
        ? `Bring ${from} down to ${num(n.goal)} (−${num(n.change)}) for ${n.rating}.`
        : `Reach ${num(n.goal)} from ${from} (+${num(n.change)}) for ${n.rating}.`;
};

const noteText = (n, k) => ({
    median_target:          `No target was set, so it was scored against the national median target of ${num(n.value)}.`,
    no_target:              'No target was set, so it earned no points.',
    no_accomplishment:      'No accomplishment was reported.',
    target_below_last_year: `The target (${num(k.target)}) is below the ${n.year} result of ${num(n.value)}.`,
    missing_inputs:         'Needs both the ongoing and the delinquent SETUP project counts.',
}[n.type] ?? '');

const bandText = computed(() => {
    const s = props.insights.bands?.standard ?? [];
    return s.filter(b => b.min > 0).map(b => `${b.min}% for ${b.label}`).join(', ');
});

// Each quarter: approved, waiting for the director, missing (over with no
// figures), or not due yet.
const quarterStates = computed(() => {
    const p = progress.value;
    if (!p) return [];
    return [1, 2, 3, 4].map(q => {
        if (p.approved.includes(q))         return { quarter: q, state: 'approved', label: 'Approved' };
        if (p.reported.includes(q))         return { quarter: q, state: 'waiting',  label: 'Awaiting approval' };
        if (p.missing_quarters.includes(q)) return { quarter: q, state: 'missing',  label: 'No figures' };
        return { quarter: q, state: 'due', label: 'Not due' };
    });
});
</script>

<style scoped>
.eyebrow { font-size: 12px; font-weight: 600; color: var(--tx-64748b); text-transform: uppercase; letter-spacing: 0.04em; }
.summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
.summary-block { padding: 18px 22px; border-right: 1px solid var(--bd-f1f5f9); }
.summary-block:last-child { border-right: none; }
.big { font-size: 34px; font-weight: 800; color: var(--tx-0f172a); line-height: 1.1; margin-top: 4px; }
.big span { font-size: 16px; font-weight: 600; color: var(--tx-64748b); }

.card-head { display: flex; align-items: center; gap: 8px; padding: 12px 16px; font-size: 14px; font-weight: 700; color: var(--tx-0f172a); flex-wrap: wrap; }
.empty-state { display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 24px 16px; color: var(--tx-64748b); font-size: 14px; text-align: center; }

.win-row { display: flex; align-items: center; gap: 12px; padding: 12px 16px; border-bottom: 1px solid var(--bd-f1f5f9); }
.num { width: 22px; height: 22px; border-radius: 50%; background: var(--bg-eef2ff); color: var(--tx-4338ca); font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
.win-gain { text-align: right; font-weight: 800; color: var(--tx-4f46e5); font-size: 20px; white-space: nowrap; line-height: 1.1; }
.win-total { padding: 12px 16px; font-size: 14px; background: var(--bg-f8fafc); }

.table-wrap { overflow-x: auto; }
.kpi-table { width: 100%; border-collapse: collapse; font-size: 13px; }
.kpi-table th { font-size: 12px; font-weight: 600; color: var(--tx-64748b); padding: 10px 12px; text-align: right; border-bottom: 1px solid var(--bd-e2e8f0); white-space: nowrap; }
.kpi-table td { padding: 10px 12px; text-align: right; border-bottom: 1px solid var(--bd-f1f5f9); vertical-align: top; }
.kpi-table .text-left { text-align: left; }
.kpi-name { min-width: 240px; }
.next-cell { min-width: 260px; }
.nowrap { white-space: nowrap; }
.note { font-size: 12px; color: #b45309; margin-top: 2px; }
.group-row td { background: var(--bg-f8fafc); font-size: 12px; font-weight: 700; color: var(--tx-0f172a); text-align: left; text-transform: uppercase; letter-spacing: 0.04em; padding: 6px 12px; }

.quarter { width: 92px; padding: 8px 10px; border-radius: 8px; border: 1px solid var(--bd-e2e8f0); text-align: center; font-size: 13px; }
.quarter--approved { background: #ecfdf5; border-color: #a7f3d0; color: #047857; }
.quarter--waiting  { background: #fffbeb; border-color: #fde68a; color: #b45309; }
.quarter--missing  { background: #fef2f2; border-color: #fecaca; color: #b91c1c; }
.quarter--due      { color: var(--tx-64748b); }
</style>
