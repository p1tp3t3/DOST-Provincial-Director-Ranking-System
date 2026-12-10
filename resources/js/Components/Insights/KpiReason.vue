<script setup>
// The province's own reason for a KPI's result (KpiReasonService), shown
// beside the result. compact keeps it to two lines, for the short lists.
defineProps({
    reason:  { type: Object,  required: true },   // { reason, by, at }
    compact: { type: Boolean, default: false },
});

const formatDate = (iso) => new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
</script>

<template>
    <div class="reason" :class="{ 'reason--compact': compact }" :title="compact ? reason.reason : ''">
        <span class="label">Province's reason:</span>
        <span class="text">{{ reason.reason }}</span>
        <span class="meta"> · {{ reason.by ?? 'former user' }}, {{ formatDate(reason.at) }}</span>
    </div>
</template>

<style scoped>
.reason { margin-top: 6px; padding: 6px 8px; border-left: 3px solid #6366f1; background: var(--bg-f8fafc); border-radius: 0 6px 6px 0; font-size: 12px; line-height: 1.45; color: var(--tx-0f172a); text-align: left; white-space: pre-line; }
.reason--compact { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; white-space: normal; }
.label { font-weight: 600; color: #4338ca; }
.meta { color: var(--tx-94a3b8); }
</style>
