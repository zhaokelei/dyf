<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ShieldCheck, UserPlus } from 'lucide-vue-next';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import EmptyState from '@/components/ui/EmptyState.vue';
import Modal from '@/components/ui/Modal.vue';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import Field from '@/components/ui/Field.vue';
import Button from '@/components/ui/Button.vue';
import Toggle from '@/components/ui/Toggle.vue';
import UserPicker from '@/components/ui/UserPicker.vue';

const props = defineProps({
    classes: { type: Array, default: () => [] },
    students: { type: Array, default: () => [] },
});

const officerModal = ref(false);
const officerClass = ref(null);
const revokeTarget = ref(null);
const actionLoading = ref(false);

const officerForm = useForm({ user_id: '', class_id: '', title: '班长' });

const officerTitles = ['班长', '副班长', '团支书', '学习委员', '生活委员', '体育委员', '文艺委员', '纪律委员', '心理委员'];

const officerCandidates = computed(() => {
    if (!officerClass.value) return [];
    return props.students.filter((user) => Number(user.class_id) === Number(officerClass.value.id));
});

const totalOfficers = computed(() => props.classes.reduce((sum, item) => sum + item.officers.length, 0));

function openOfficerModal(item) {
    officerClass.value = item;
    officerForm.clearErrors();
    officerForm.defaults({ user_id: '', class_id: item.id, title: '班长' });
    officerForm.reset();
    officerModal.value = true;
}

function submitOfficer() {
    officerForm.post('/admin/organization/class-officers', {
        preserveScroll: true,
        onSuccess: () => { officerModal.value = false; },
    });
}

function confirmRevoke() {
    const target = revokeTarget.value;
    if (!target) return;
    actionLoading.value = true;
    router.delete(`/admin/organization/class-officers/${target.user.id}/${target.class.id}`, {
        preserveScroll: true,
        onFinish: () => { actionLoading.value = false; revokeTarget.value = null; },
    });
}

function togglePersonalReview(item, officer, enabled) {
    router.patch(
        `/admin/organization/class-officers/${officer.id}/${item.id}/review-permission`,
        { enabled },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head title="班干部管理" />

    <AuthenticatedLayout>
        <div class="space-y-6">
            <PageHeader
                title="班干部管理"
                description="为管辖班级任命或撤销班干部。辅导员发布的活动申请班干部默认可审核；学生自主申报的普通申请需为班干部单独开启“审核普通申请”开关（可随时关闭）。"
            />

            <div class="grid gap-4 sm:grid-cols-3">
                <Card>
                    <p class="text-xs font-medium text-slate-500">管辖班级</p>
                    <p class="mt-1 text-2xl font-semibold text-slate-800">{{ classes.length }}</p>
                </Card>
                <Card>
                    <p class="text-xs font-medium text-slate-500">班干部人数</p>
                    <p class="mt-1 text-2xl font-semibold text-slate-800">{{ totalOfficers }}</p>
                </Card>
                <Card>
                    <p class="text-xs font-medium text-slate-500">本班学生总数</p>
                    <p class="mt-1 text-2xl font-semibold text-slate-800">{{ students.length }}</p>
                </Card>
            </div>

            <div v-if="classes.length" class="space-y-4">
                <Card v-for="item in classes" :key="item.id">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-sm font-semibold text-slate-800">{{ item.name }}</p>
                            <p class="text-xs text-slate-400">{{ item.college_name }}<span v-if="item.grade"> · {{ item.grade }}</span></p>
                        </div>
                        <Button variant="secondary" @click="openOfficerModal(item)">
                            <UserPlus class="h-4 w-4" />
                            配置班干部
                        </Button>
                    </div>

                    <div class="mt-4">
                        <div v-if="item.officers.length" class="flex flex-col gap-2">
                            <div
                                v-for="officer in item.officers"
                                :key="`officer-${officer.id}`"
                                :data-officer-id="officer.id"
                                class="flex flex-wrap items-center gap-3 rounded-xl border border-amber-100 bg-amber-50/60 px-3 py-2 text-xs text-amber-800"
                            >
                                <span class="inline-flex items-center gap-1">
                                    <ShieldCheck class="h-3.5 w-3.5" />
                                    {{ officer.name }} · {{ officer.title }}
                                </span>
                                <span class="inline-flex items-center gap-2 border-l border-amber-200 pl-3">
                                    <span class="text-[11px] text-amber-600">审核普通申请</span>
                                    <Toggle
                                        :model-value="officer.can_review_personal"
                                        @update:model-value="(value) => togglePersonalReview(item, officer, value)"
                                    />
                                    <span class="text-[11px]" :class="officer.can_review_personal ? 'text-emerald-600' : 'text-slate-400'">
                                        {{ officer.can_review_personal ? '已开启' : '未开启' }}
                                    </span>
                                </span>
                                <button type="button" class="ml-auto text-amber-400 hover:text-amber-700" @click="revokeTarget = { user: officer, class: item }">卸任</button>
                            </div>
                        </div>
                        <p v-else class="text-xs text-slate-400">尚未任命班干部。</p>
                        <p class="mt-3 text-[11px] leading-relaxed text-slate-400">
                            辅导员发布的活动申请，班干部默认可审核；学生自主申报的普通申请需单独开启“审核普通申请”开关。
                        </p>
                    </div>
                </Card>
            </div>
            <EmptyState v-else title="你尚未被授权管理任何班级" description="请联系学院管理员为你配置管辖班级。" />
        </div>

        <Modal :open="officerModal" title="配置班干部" :description="officerClass ? `${officerClass.college_name ?? ''} · ${officerClass.name}` : ''" @update:open="officerModal = false">
            <form class="space-y-4" @submit.prevent="submitOfficer">
                <Field label="本班学生" :error="officerForm.errors.user_id" required hint="班干部保留学生身份，仍可正常提交德育分申请">
                    <UserPicker v-model="officerForm.user_id" :users="officerCandidates" placeholder="搜索本班学生姓名或学号" />
                </Field>
                <Field label="职务" :error="officerForm.errors.title" required>
                    <select v-model="officerForm.title" class="input">
                        <option v-for="title in officerTitles" :key="title" :value="title">{{ title }}</option>
                    </select>
                </Field>
                <p v-if="officerForm.errors.class_id" class="text-xs text-rose-600">{{ officerForm.errors.class_id }}</p>
                <p class="rounded-lg bg-brand-50 px-3 py-2 text-xs leading-relaxed text-brand-700">
                    班干部可以在学生页面进入「班干部审批」，审核本班同学的个人申请与辅导员发布的活动申请（不能审核自己的申请）。学生的提交申请、查看德育分等功能不受影响。
                </p>
                <div class="flex justify-end gap-2">
                    <Button variant="secondary" @click="officerModal = false">取消</Button>
                    <Button type="submit" :loading="officerForm.processing">授权</Button>
                </div>
            </form>
        </Modal>

        <ConfirmDialog
            :open="!!revokeTarget"
            title="卸任班干部"
            :message="`确认卸任“${revokeTarget?.user?.name ?? ''}”的 ${revokeTarget?.class?.name ?? ''} ${revokeTarget?.user?.title ?? ''}职务吗？卸任后其学生身份与申请功能不受影响。`"
            confirm-text="确认卸任"
            danger
            :loading="actionLoading"
            @update:open="revokeTarget = null"
            @confirm="confirmRevoke"
        />
    </AuthenticatedLayout>
</template>
