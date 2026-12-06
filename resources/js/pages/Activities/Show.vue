<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, PencilLine, Trash2, Users } from 'lucide-vue-next';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Badge from '@/components/ui/Badge.vue';
import EmptyState from '@/components/ui/EmptyState.vue';
import Pagination from '@/components/ui/Pagination.vue';
import Field from '@/components/ui/Field.vue';
import Button from '@/components/ui/Button.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import { formatDate, signedScore } from '@/lib/format';

const props = defineProps({
    activity: { type: Object, required: true },
    applications: { type: Object, required: true },
    statusCounts: { type: Object, default: () => ({ total: 0, pending: 0, approved: 0, rejected: 0, withdrawn: 0 }) },
    today: { type: String, default: '' },
});

const renameForm = useForm({ title: props.activity.title });
const deleteOpen = ref(false);
const deleting = ref(false);

const statusInfo = computed(() => {
    if (props.activity.status !== 'open') {
        return ['已停止', 'bg-slate-100 text-slate-500 ring-slate-200'];
    }

    if (props.activity.deadline && props.activity.deadline < props.today) {
        return ['已截止', 'bg-amber-50 text-amber-700 ring-amber-200'];
    }

    return ['申请中', 'bg-emerald-50 text-emerald-700 ring-emerald-200'];
});

function submitRename() {
    renameForm.put(`/admin/activities/${props.activity.id}`, { preserveScroll: true });
}

function confirmDelete() {
    if (deleting.value) return;
    deleting.value = true;
    router.delete(`/admin/activities/${props.activity.id}`, {
        onFinish: () => {
            deleting.value = false;
            deleteOpen.value = false;
        },
    });
}
</script>

<template>
    <Head :title="activity.title" />

    <AuthenticatedLayout>
        <PageHeader
            :title="activity.title"
            description="活动详情与申请人名单；可修改活动名称或删除活动"
        >
            <template #actions>
                <Link href="/admin/activities" class="btn-secondary">
                    <ArrowLeft class="h-4 w-4" />
                    返回活动列表
                </Link>
            </template>
        </PageHeader>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <Card class="lg:col-span-2" title="活动信息">
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">活动类别</dt>
                        <dd class="font-medium text-slate-800">{{ activity.category?.name }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">活动分值</dt>
                        <dd class="font-semibold text-slate-800">{{ signedScore(activity.score) }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">活动日期</dt>
                        <dd class="font-medium text-slate-800">{{ formatDate(activity.applied_on) }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">申请截止</dt>
                        <dd class="font-medium text-slate-800">{{ activity.deadline ? formatDate(activity.deadline) : '不限' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">学期</dt>
                        <dd class="font-medium text-slate-800">{{ activity.semester?.name ?? '—' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-slate-500">状态</dt>
                        <dd>
                            <span :class="['inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset', statusInfo[1]]">
                                {{ statusInfo[0] }}
                            </span>
                        </dd>
                    </div>
                    <div v-if="activity.description" class="sm:col-span-2">
                        <dt class="text-slate-500">活动说明</dt>
                        <dd class="mt-1 whitespace-pre-line text-slate-700">{{ activity.description }}</dd>
                    </div>
                </dl>

                <form class="mt-5 border-t border-slate-100 pt-5" @submit.prevent="submitRename">
                    <Field label="活动名称" :error="renameForm.errors.title" required hint="修改后会同步更新该活动下已提交的申请与成绩记录">
                        <input v-model="renameForm.title" type="text" maxlength="200" class="input" />
                    </Field>
                    <div class="mt-3 flex justify-end">
                        <Button type="submit" variant="secondary" :loading="renameForm.processing">
                            <PencilLine class="h-4 w-4" />
                            保存名称
                        </Button>
                    </div>
                </form>
            </Card>

            <div class="space-y-4">
                <Card title="申请统计">
                    <div class="grid grid-cols-2 gap-3">
                        <div class="rounded-xl bg-slate-50 px-3 py-2.5">
                            <p class="text-xs text-slate-500">申请人数</p>
                            <p class="mt-1 text-xl font-semibold text-slate-800">{{ statusCounts.total }}</p>
                        </div>
                        <div class="rounded-xl bg-amber-50 px-3 py-2.5">
                            <p class="text-xs text-amber-700">待审核</p>
                            <p class="mt-1 text-xl font-semibold text-amber-800">{{ statusCounts.pending }}</p>
                        </div>
                        <div class="rounded-xl bg-emerald-50 px-3 py-2.5">
                            <p class="text-xs text-emerald-700">已通过</p>
                            <p class="mt-1 text-xl font-semibold text-emerald-800">{{ statusCounts.approved }}</p>
                        </div>
                        <div class="rounded-xl bg-rose-50 px-3 py-2.5">
                            <p class="text-xs text-rose-700">已驳回</p>
                            <p class="mt-1 text-xl font-semibold text-rose-800">{{ statusCounts.rejected }}</p>
                        </div>
                    </div>
                </Card>

                <Card title="删除活动">
                    <p class="text-xs leading-relaxed text-slate-500">
                        删除后学生不能再看到该活动；已提交的申请与成绩记录会保留，并转为普通自主申请。
                    </p>
                    <button type="button" class="btn-secondary mt-3 !px-3 !py-1.5 text-xs text-rose-600 hover:text-rose-700" @click="deleteOpen = true">
                        <Trash2 class="h-3.5 w-3.5" />
                        删除这个活动
                    </button>
                </Card>
            </div>
        </div>

        <Card class="mt-4" title="申请人名单" :description="`共 ${statusCounts.total} 人申请`" :padding="false">
            <div v-if="applications.data.length">
                <div class="divide-y divide-slate-100 px-4 md:hidden">
                    <div v-for="item in applications.data" :key="`app-${item.id}`" class="py-3.5">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="text-sm font-semibold text-slate-800">{{ item.user?.name }}</span>
                            <Badge :status="item.status" />
                        </div>
                        <p class="mt-0.5 text-xs text-slate-400">{{ item.user?.student_id }} · {{ item.user?.class_name }}</p>
                        <p class="mt-0.5 text-xs text-slate-500">
                            申请 {{ signedScore(item.final_score ?? item.score) }} 分 · 活动日期 {{ formatDate(item.applied_on) }}
                        </p>
                    </div>
                </div>

                <div class="table-wrap hidden md:block">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>申请人</th>
                                <th class="hidden sm:table-cell">班级</th>
                                <th>类别</th>
                                <th class="text-right">分值</th>
                                <th class="hidden lg:table-cell">活动日期</th>
                                <th class="hidden xl:table-cell">提交时间</th>
                                <th>状态</th>
                                <th class="hidden lg:table-cell">审核人</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in applications.data" :key="`app-${item.id}`">
                                <td>
                                    <p class="font-medium text-slate-800">{{ item.user?.name }}</p>
                                    <p class="text-xs text-slate-400">{{ item.user?.student_id }}</p>
                                </td>
                                <td class="hidden whitespace-nowrap text-slate-600 sm:table-cell">{{ item.user?.class_name }}</td>
                                <td class="whitespace-nowrap text-slate-600">{{ item.category?.name }}</td>
                                <td class="text-right font-semibold text-slate-800">
                                    {{ signedScore(item.final_score ?? item.score) }}
                                </td>
                                <td class="hidden whitespace-nowrap text-slate-500 lg:table-cell">{{ formatDate(item.applied_on) }}</td>
                                <td class="hidden whitespace-nowrap text-slate-400 xl:table-cell">{{ formatDate(item.created_at, true) }}</td>
                                <td><Badge :status="item.status" /></td>
                                <td class="hidden whitespace-nowrap text-slate-500 lg:table-cell">{{ item.reviewer?.name || '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <Pagination :paginator="applications" @change="(url) => router.get(url, {}, { preserveScroll: true })" />
            </div>
            <div v-else class="p-5">
                <EmptyState title="还没有学生申请" description="学生提交申请后，这里会显示具体申请人名单" />
            </div>
        </Card>

        <ConfirmDialog
            :open="deleteOpen"
            title="删除活动"
            :message="`确认删除“${activity.title}”吗？删除后学生不能再申请；已提交的 ${statusCounts.total} 条申请与相关成绩记录会保留，并转为普通自主申请。`"
            confirm-text="确认删除"
            danger
            :loading="deleting"
            @update:open="deleteOpen = false"
            @confirm="confirmDelete"
        />
    </AuthenticatedLayout>
</template>
