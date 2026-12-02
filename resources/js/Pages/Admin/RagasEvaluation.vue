<template>
    <div class="flex h-screen bg-[#f1f5f9] font-sans selection:bg-indigo-500 selection:text-white">
        <AdminSidebar :user="user" />

        <main class="flex h-screen flex-1 flex-col overflow-hidden">
            <AdminHeader title="RAGAS Evaluation" :user="user" />

            <div class="relative flex-1 overflow-y-auto">
                <div class="mx-auto max-w-7xl space-y-6 p-5 lg:p-8">
                    <AdminPageHeader
                        eyebrow="AI quality assurance"
                        title="Synthetic RAGAS evaluation"
                        description="Generate synthetic anonymized cardiovascular cases, run them through the AI abstract + critic flow, and compute a real RAGAS Faithfulness score on the deployment server."
                    />

                    <div class="grid gap-6 xl:grid-cols-3">
                        <AdminSectionCard
                            class="xl:col-span-1"
                            title="Run evaluation"
                            subtitle="Batch job. No real patient data is used."
                        >
                            <form class="space-y-4" @submit.prevent="runEvaluation">
                                <div>
                                    <label class="mb-1.5 block text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Synthetic cases</label>
                                    <input v-model.number="form.count" type="number" min="1" max="200" class="w-full rounded-xl border border-gray-200 bg-slate-50 px-3.5 py-2.5 text-sm font-medium text-slate-800 outline-none focus:border-indigo-400 focus:bg-white focus:ring-2 focus:ring-indigo-500/15" />
                                    <p class="mt-1 text-[11px] text-gray-500">Recommended: 100. Costs API credits (generation + critic + evaluator).</p>
                                    <p v-if="form.errors.count" class="mt-1 text-xs font-bold text-red-500">{{ form.errors.count }}</p>
                                </div>

                                <div>
                                    <label class="mb-1.5 block text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Faithfulness threshold</label>
                                    <input v-model.number="form.threshold" type="number" min="0" max="1" step="0.01" class="w-full rounded-xl border border-gray-200 bg-slate-50 px-3.5 py-2.5 text-sm font-medium text-slate-800 outline-none focus:border-indigo-400 focus:bg-white focus:ring-2 focus:ring-indigo-500/15" />
                                    <p v-if="form.errors.threshold" class="mt-1 text-xs font-bold text-red-500">{{ form.errors.threshold }}</p>
                                </div>

                                <div>
                                    <label class="mb-1.5 block text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Seed</label>
                                    <input v-model.number="form.seed" type="number" class="w-full rounded-xl border border-gray-200 bg-slate-50 px-3.5 py-2.5 text-sm font-medium text-slate-800 outline-none focus:border-indigo-400 focus:bg-white focus:ring-2 focus:ring-indigo-500/15" />
                                    <p class="mt-1 text-[11px] text-gray-500">Deterministic synthetic case generation.</p>
                                </div>

                                <div>
                                    <label class="mb-1.5 block text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Context sources</label>
                                    <div class="grid gap-2 sm:grid-cols-3">
                                        <label class="flex items-center gap-2 rounded-xl border border-gray-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-700">
                                            <input v-model="form.sources" type="checkbox" value="emr" disabled class="h-4 w-4 rounded border-gray-300 text-indigo-600" />
                                            <span>EMR</span>
                                        </label>
                                        <label class="flex items-center gap-2 rounded-xl border border-gray-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-700">
                                            <input v-model="form.sources" type="checkbox" value="pubmed" class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                                            <span>PubMed</span>
                                        </label>
                                        <label class="flex items-center gap-2 rounded-xl border border-gray-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-700">
                                            <input v-model="form.sources" type="checkbox" value="guidelines" class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                                            <span>PhilHeart</span>
                                        </label>
                                    </div>
                                    <p class="mt-1 text-[11px] text-gray-500">EMR is always included. Uncheck PubMed and PhilHeart to evaluate EMR-only grounding.</p>
                                    <p v-if="form.errors.sources" class="mt-1 text-xs font-bold text-red-500">{{ form.errors.sources }}</p>
                                </div>

                                <div v-if="flashSuccess" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-bold text-emerald-700">
                                    {{ flashSuccess }}
                                </div>
                                <div v-if="form.errors.ragas" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-700">
                                    {{ form.errors.ragas }}
                                </div>

                                <button
                                    type="submit"
                                    :disabled="form.processing || status.status === 'running' || status.status === 'queued'"
                                    class="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-60"
                                >
                                    <FlaskConical class="h-4 w-4" />
                                    <span v-if="status.status === 'running' || status.status === 'queued'">Evaluation runningâ€¦</span>
                                    <span v-else-if="form.processing">Queueingâ€¦</span>
                                    <span v-else>Run {{ form.count }}-case RAGAS test</span>
                                </button>
                            </form>
                        </AdminSectionCard>

                        <AdminSectionCard class="xl:col-span-2" title="Status & report" subtitle="Status refreshes automatically while running.">
                            <div class="space-y-5">
                                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                    <div class="rounded-xl border border-gray-200 bg-slate-50 p-4">
                                        <p class="text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Status</p>
                                        <p class="mt-1 text-lg font-black" :class="statusClass">{{ status.status || 'idle' }}</p>
                                    </div>
                                    <div class="rounded-xl border border-gray-200 bg-slate-50 p-4">
                                        <p class="text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Avg faithfulness</p>
                                        <p class="mt-1 text-lg font-black text-slate-800">{{ formatScore(report?.average_faithfulness ?? status.summary?.average_faithfulness) }}</p>
                                    </div>
                                    <div class="rounded-xl border border-gray-200 bg-slate-50 p-4">
                                        <p class="text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Samples</p>
                                        <p class="mt-1 text-lg font-black text-slate-800">{{ report?.sample_count ?? status.summary?.sample_count ?? 'â€”' }}</p>
                                    </div>
                                    <div class="rounded-xl border border-gray-200 bg-slate-50 p-4">
                                        <p class="text-[10px] font-extrabold tracking-widest text-gray-500 uppercase">Pass</p>
                                        <p class="mt-1 text-lg font-black" :class="(report?.passed ?? status.summary?.passed) ? 'text-emerald-600' : 'text-slate-800'">
                                            {{ (report?.passed ?? status.summary?.passed) === undefined ? 'â€”' : ((report?.passed ?? status.summary?.passed) ? 'YES' : 'NO') }}
                                        </p>
                                    </div>
                                </div>

                                <div class="rounded-xl border border-gray-200 bg-white p-4 text-sm text-slate-700">
                                    <div class="grid gap-2 sm:grid-cols-2">
                                        <p><span class="font-bold text-slate-500">Queued:</span> {{ status.queued_at || 'â€”' }}</p>
                                        <p><span class="font-bold text-slate-500">Started:</span> {{ status.started_at || 'â€”' }}</p>
                                        <p><span class="font-bold text-slate-500">Finished:</span> {{ status.finished_at || 'â€”' }}</p>
                                        <p><span class="font-bold text-slate-500">Exit code:</span> {{ status.exit_code ?? 'â€”' }}</p>
                                        <p class="sm:col-span-2"><span class="font-bold text-slate-500">Sources:</span> {{ status.sources || 'â€”' }}</p>
                                        <p class="sm:col-span-2"><span class="font-bold text-slate-500">Dataset:</span> {{ status.output }}</p>
                                        <p class="sm:col-span-2"><span class="font-bold text-slate-500">Report:</span> {{ status.report }}</p>
                                    </div>
                                    <p v-if="status.error" class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-xs font-medium text-red-700 whitespace-pre-wrap">{{ status.error }}</p>
                                </div>

                                <div v-if="report?.samples?.length" class="overflow-hidden rounded-xl border border-gray-200">
                                    <div class="border-b border-gray-200 bg-slate-50 px-4 py-3 text-xs font-extrabold tracking-widest text-gray-500 uppercase">Sample scores</div>
                                    <div class="max-h-80 overflow-auto">
                                        <table class="min-w-full text-left text-sm">
                                            <thead class="sticky top-0 bg-white text-xs uppercase text-gray-500">
                                                <tr>
                                                    <th class="px-4 py-2">#</th>
                                                    <th class="px-4 py-2">Case</th>
                                                    <th class="px-4 py-2">Faithfulness</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr v-for="row in report.samples" :key="row.sample" class="border-t border-gray-100">
                                                    <td class="px-4 py-2 font-medium text-slate-700">{{ row.sample }}</td>
                                                    <td class="px-4 py-2 text-slate-600">{{ row.case_id || row.soap_note_id || 'â€”' }}</td>
                                                    <td class="px-4 py-2 font-bold" :class="row.faithfulness >= (report.pass_threshold ?? 0.7) ? 'text-emerald-600' : 'text-amber-600'">{{ formatScore(row.faithfulness) }}</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <p class="text-[11px] leading-relaxed text-gray-500">
                                    This runs on the server via queue/command. It uses synthetic anonymized cases only. Ensure Python + <code>scripts/ragas/requirements.txt</code> are installed and evaluator API keys (<code>OPENROUTER_API_KEY</code> or <code>OPENAI_API_KEY</code>) are configured in the deployment environment.
                                </p>
                            </div>
                        </AdminSectionCard>
                    </div>
                </div>
            </div>
        </main>
    </div>
</template>

<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { FlaskConical } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AdminHeader from '@/components/AdminHeader.vue';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import AdminSectionCard from '@/components/admin/AdminSectionCard.vue';
import AdminSidebar from '@/components/AdminSidebar.vue';

type RagasStatus = {
    status?: string;
    count?: number;
    threshold?: number;
    seed?: number;
    sources?: string;
    output?: string;
    report?: string;
    queued_at?: string | null;
    started_at?: string | null;
    finished_at?: string | null;
    exit_code?: number | null;
    error?: string | null;
    summary?: { sample_count?: number; average_faithfulness?: number; minimum_faithfulness?: number; maximum_faithfulness?: number; passed?: boolean } | null;
    report_data?: any;
};

const props = defineProps<{ user: { name?: string }; ragas: RagasStatus }>();
const page = usePage();
const status = ref<RagasStatus>(props.ragas || { status: 'idle' });
const report = computed(() => status.value.report_data || null);
const flashSuccess = computed(() => (page.props.flash as any)?.success as string | undefined);

const form = useForm({
    count: props.ragas?.count ?? 100,
    threshold: props.ragas?.threshold ?? 0.7,
    seed: props.ragas?.seed ?? 20261130,
    sources: (props.ragas?.sources ?? 'emr,pubmed,guidelines').split(',').filter(Boolean),
});

const statusClass = computed(() => {
    switch (status.value.status) {
        case 'completed': return 'text-emerald-600';
        case 'failed': return 'text-red-600';
        case 'running':
        case 'queued': return 'text-amber-600';
        default: return 'text-slate-800';
    }
});

function formatScore(value: unknown): string {
    if (typeof value !== 'number' || Number.isNaN(value)) return 'â€”';
    return value.toFixed(4);
}

async function refreshStatus() {
    try {
        const res = await fetch('/admin/ragas-evaluation/status', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (res.ok) status.value = await res.json();
    } catch {
        // ignore polling errors
    }
}

function runEvaluation() {
    router.post('/admin/ragas-evaluation/run', {
        count: form.count,
        threshold: form.threshold,
        seed: form.seed,
        sources: form.sources,
    }, {
        preserveScroll: true,
        onSuccess: () => { void refreshStatus(); },
        onError: () => {},
    });
}

let timer: number | undefined;
onMounted(() => {
    void refreshStatus();
    timer = window.setInterval(() => {
        if (['queued', 'running'].includes(status.value.status || '')) void refreshStatus();
    }, 5000);
});
onBeforeUnmount(() => { if (timer) window.clearInterval(timer); });
</script>

