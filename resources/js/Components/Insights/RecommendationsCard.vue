<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';

// The AI recommendations on the Performance Insights page
// (KpiRecommendationService). Written in the background when someone asks;
// while one is being written this checks back every few seconds.
const props = defineProps({
    // { enabled, provider, has_data, status: null|pending|ready|failed, stale, stuck,
    //   summary, items: [{ title, kpis: [{ code, name }], action, rationale, priority }],
    //   model, generated_at, error }
    recommendations: { type: Object, required: true },
    year:            { type: Number, required: true },
    url:             { type: String, required: true },   // POST here to ask
    released:        { type: Boolean, default: false },
});

const page      = usePage();
const isCentral = computed(() => ['super_admin', 'sub_admin'].includes(page.props.auth?.user?.role));
const r         = computed(() => props.recommendations);

const writing = computed(() => r.value.status === 'pending' && !r.value.stuck);
const canAsk  = computed(() => r.value.enabled && r.value.has_data && !writing.value
    && (r.value.status !== 'ready' || r.value.stale));

const PRIORITY = { high: { label: 'High priority', color: 'error' }, medium: { label: 'Medium', color: 'amber-darken-3' }, low: { label: 'Low', color: 'blue-grey' } };
const introText = computed(() => (props.released
    ? `the ${props.year} official results: what to do next to earn more points`
    : `the ${props.year} figures so far: what to do in the rest of the year to reach the targets`));
const formatDate = (iso) => new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });

// ── Asking ───────────────────────────────────────────────────────────────
const sending = ref(false);
const error   = ref(null);
const ask = () => {
    router.post(props.url, {}, {
        only:           ['recommendations'],
        preserveScroll: true,
        preserveState:  true,
        onStart:  () => { sending.value = true; error.value = null; },
        onFinish: () => { sending.value = false; },
        onError:  (errors) => { error.value = errors.recommendations ?? Object.values(errors)[0]; },
    });
};

// ── Checking back while it's written ─────────────────────────────────────
let timer = null;
const stopPolling = () => { clearInterval(timer); timer = null; };
watch(writing, (on) => {
    stopPolling();
    if (on) timer = setInterval(() => router.reload({ only: ['recommendations'] }), 5000);
}, { immediate: true });
onBeforeUnmount(stopPolling);
</script>

<template>
    <!-- Switched off: only central office is told why -->
    <v-card v-if="!r.enabled && isCentral" border elevation="0" rounded="lg" class="pa-5 d-flex gap-4 align-start">
        <v-icon color="blue-grey" size="28">mdi-robot-off-outline</v-icon>
        <div>
            <div class="text-subtitle-2 font-weight-bold">AI recommendations are switched off</div>
            <div class="text-body-2 text-medium-emphasis mt-1">
                They're written by {{ r.provider }} from each province's KPI figures and reasons. They stay off until DOST
                decides who holds the API key and clears sending this data to an outside AI service. Then set
                <code>GEMINI_API_KEY</code> and <code>AI_RECOMMENDATIONS_ENABLED=true</code> on the server
                (or <code>AI_PROVIDER=anthropic</code> with <code>ANTHROPIC_API_KEY</code> for Claude).
            </div>
        </div>
    </v-card>

    <v-card v-else-if="r.enabled" border elevation="0" rounded="lg">
        <div class="head">
            <v-icon size="16" color="deep-purple">mdi-creation-outline</v-icon>
            <span>Recommendations</span>
            <v-chip size="x-small" color="deep-purple" variant="tonal">AI-generated</v-chip>
            <v-btn v-if="canAsk" size="small" color="deep-purple" variant="flat" class="ml-auto" :loading="sending"
                   :prepend-icon="r.status ? 'mdi-refresh' : 'mdi-creation'" @click="ask">
                {{ r.status === 'ready' ? 'Write again' : r.status ? 'Try again' : 'Write recommendations' }}
            </v-btn>
        </div>
        <v-divider />

        <v-alert v-if="error" type="error" variant="tonal" density="compact" class="ma-4 mb-0">{{ error }}</v-alert>

        <!-- Nothing to go on -->
        <div v-if="!r.has_data" class="empty">There are no {{ year }} KPI results to base recommendations on yet.</div>

        <!-- Being written -->
        <div v-else-if="writing" class="empty">
            <v-progress-circular indeterminate color="deep-purple" size="28" width="3" />
            <div>Writing the recommendations from the {{ year }} figures. This takes about a minute.</div>
        </div>

        <template v-else>
            <v-alert v-if="r.stuck" type="warning" variant="tonal" density="compact" class="ma-4 mb-0">
                This is taking longer than expected. The background worker may not be running. Try again, or tell the system administrator.
            </v-alert>
            <v-alert v-else-if="r.status === 'failed'" type="error" variant="tonal" density="compact" class="ma-4 mb-0">
                {{ r.error ?? "The recommendations couldn't be written." }}
            </v-alert>
            <v-alert v-if="r.stale" type="info" variant="tonal" density="compact" class="ma-4 mb-0">
                The figures or reasons have changed since these were written.
            </v-alert>

            <!-- Written -->
            <template v-if="r.items?.length">
                <div v-if="r.summary" class="summary">{{ r.summary }}</div>
                <div v-for="(item, i) in r.items" :key="i" class="item">
                    <span class="num">{{ i + 1 }}</span>
                    <div class="flex-grow-1" style="min-width:0;">
                        <div class="d-flex align-center gap-2 flex-wrap">
                            <span class="text-body-1 font-weight-bold">{{ item.title }}</span>
                            <v-chip size="x-small" variant="tonal" :color="PRIORITY[item.priority]?.color">{{ PRIORITY[item.priority]?.label }}</v-chip>
                        </div>
                        <div class="text-body-2 mt-1">{{ item.action }}</div>
                        <div v-if="item.rationale" class="text-body-2 text-medium-emphasis mt-1"><strong>Why:</strong> {{ item.rationale }}</div>
                        <div v-if="item.kpis.length" class="d-flex flex-wrap gap-1 mt-2">
                            <v-chip v-for="k in item.kpis" :key="k.code" size="x-small" variant="outlined">{{ k.name }}</v-chip>
                        </div>
                    </div>
                </div>
                <div class="foot">
                    Written by an AI model ({{ r.model }}) on {{ formatDate(r.generated_at) }} from the {{ year }} figures and the province's reasons.
                    It can be wrong: check it against the figures before acting on it.
                </div>
            </template>

            <!-- Not asked for yet -->
            <div v-else-if="!r.status" class="intro">
                <div class="text-body-2">
                    Ask for recommendations written from {{ introText }}.
                </div>
                <div class="text-caption text-medium-emphasis mt-2">
                    Sent to {{ r.provider }}: the {{ year }} KPI names, targets, figures{{ released ? ', ratings and points' : '' }} and the province's reasons.
                    Not the province's name, and no one's name.
                </div>
            </div>
        </template>
    </v-card>
</template>

<style scoped>
.head { display: flex; align-items: center; gap: 8px; padding: 12px 16px; font-size: 14px; font-weight: 700; color: var(--tx-0f172a); flex-wrap: wrap; }
.empty { display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 28px 16px; color: var(--tx-64748b); font-size: 14px; text-align: center; }
.summary { padding: 14px 16px 4px; font-size: 14px; color: var(--tx-0f172a); }
.item { display: flex; gap: 12px; padding: 14px 16px; border-bottom: 1px solid var(--bd-f1f5f9); }
.item:last-of-type { border-bottom: none; }
.num { width: 24px; height: 24px; border-radius: 50%; background: #f3e8ff; color: #7e22ce; font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; margin-top: 2px; }
.foot { padding: 10px 16px; font-size: 12px; color: var(--tx-64748b); background: var(--bg-f8fafc); border-top: 1px solid var(--bd-f1f5f9); }
.intro { padding: 16px; }
code { font-size: 12px; }
</style>
