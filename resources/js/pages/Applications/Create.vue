<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, ArrowLeft, CalendarRange, Check, Info, Lock, Megaphone } from 'lucide-vue-next';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';
import PageHeader from '@/components/ui/PageHeader.vue';
import Card from '@/components/ui/Card.vue';
import Badge from '@/components/ui/Badge.vue';
import Field from '@/components/ui/Field.vue';
import FileInput from '@/components/ui/FileInput.vue';
import Button from '@/components/ui/Button.vue';

const props = defineProps({
    categories: { type: Array, default: () => [] },
    activities: { type: Array, default: () => [] },
    currentSemester: { type: Object, default: null },
    selectedCategory: { type: Number, default: null },
    selectedActivity: { type: Number, default: null },
    volunteer: { type: Object, default: () => ({ programs: [] }) },
});

const page = usePage();

const now = new Date();
const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;

const initialCategory = props.categories.find((item) => item.id === props.selectedCategory) ?? null;

const form = useForm({
    activity_id: '',
    category_id: initialCategory?.id ?? '',
    volunteer_program_id: '',
    activity_name: '',
    applied_on: today,
    score: initialCategory?.code === 'volunteer' ? 0 : '',
    description: '',
    evidence: [],
});

const activityId = ref(props.selectedActivity ?? '');
const chosenActivity = computed(
    () => props.activities.find((item) => String(item.id) === String(activityId.value)) ?? null,
);
const activityLocked = computed(() => chosenActivity.value !== null);

const selected = computed(() => props.categories.find((item) => item.id === form.category_id) ?? null);
const isVolunteerSelected = computed(() => selected.value?.code === 'volunteer');
const volunteerPrograms = computed(() => props.volunteer?.programs ?? []);
const availablePrograms = computed(() => volunteerPrograms.value.filter((item) => !item.limit_reached));
const selectedVolunteerProgram = computed(
    () => volunteerPrograms.value.find((item) => String(item.id) === String(form.volunteer_program_id)) ?? null,
);

function selectActivity(activity) {
    if (String(activityId.value) === String(activity.id)) {
        clearActivity();

        return;
    }

    activityId.value = activity.id;
    form.category_id = activity.category_id;
    form.volunteer_program_id = '';
    form.activity_name = activity.title;
    form.applied_on = activity.applied_on;
    form.score = activity.score;

    if (!form.description) {
        form.description = `参加“${activity.title}”`;
    }
}

function clearActivity() {
    activityId.value = '';
    form.category_id = '';
    form.volunteer_program_id = '';
    form.activity_name = '';
    form.applied_on = today;
    form.score = '';
}

function selectCategory(category) {
    if (activityLocked.value) {
        return;
    }

    form.category_id = category.id;

    if (category.code === 'volunteer') {
        form.score = 0;
    } else {
        form.volunteer_program_id = '';

        if (category.default_score) {
            form.score = category.default_score;
        }
    }
}

function onProgramChange() {
    const program = selectedVolunteerProgram.value;

    if (program && !form.activity_name) {
        form.activity_name = program.name;
    }
}

function submit() {
    form.activity_id = activityId.value || '';

    form.post('/applications', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <Head title="提交申请" />

    <AuthenticatedLayout>
        <PageHeader title="提交申请" description="选择活动类别并上传证明材料，提交后等待管理员审核">
            <template #actions>
                <Link href="/applications" class="btn-secondary">
                    <ArrowLeft class="h-4 w-4" />
                    返回我的申请
                </Link>
            </template>
        </PageHeader>

        <div v-if="!currentSemester" class="mb-4 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-700">
            <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
            系统尚未设置当前学期，暂时无法提交申请，请联系管理员。
        </div>

        <form class="grid grid-cols-1 gap-4 lg:grid-cols-3" @submit.prevent="submit">
            <div class="space-y-4 lg:col-span-2">
                <Card
                    v-if="activities.length"
                    title="辅导员发布的活动"
                    description="选择后可一键申请，活动类别、名称、日期与分值由辅导员统一设置，不能自行修改"
                >
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <button
                            v-for="activity in activities"
                            :key="activity.id"
                            type="button"
                            :class="[
                                'relative rounded-xl border p-4 text-left transition',
                                String(activityId) === String(activity.id)
                                    ? 'border-brand-500 bg-brand-50/40 ring-2 ring-brand-500/15'
                                    : 'border-slate-200 hover:border-slate-300 hover:bg-slate-50/60',
                            ]"
                            @click="selectActivity(activity)"
                        >
                            <span
                                v-if="String(activityId) === String(activity.id)"
                                class="absolute right-3 top-3 flex h-5 w-5 items-center justify-center rounded-full bg-brand-600 text-white"
                            >
                                <Check class="h-3 w-3" />
                            </span>
                            <div class="flex flex-wrap items-center gap-2 pr-6">
                                <Megaphone class="h-3.5 w-3.5 text-brand-500" />
                                <span class="text-sm font-semibold text-slate-800">{{ activity.title }}</span>
                                <span class="rounded-full bg-brand-50 px-2 py-0.5 text-[11px] font-medium text-brand-700">
                                    {{ activity.score }} 分
                                </span>
                            </div>
                            <p class="mt-1.5 text-xs text-slate-500">
                                {{ activity.category_name }} · 活动日期 {{ activity.applied_on }}
                                <span v-if="activity.deadline"> · 截止 {{ activity.deadline }}</span>
                            </p>
                            <p v-if="activity.description" class="mt-1 line-clamp-2 text-xs leading-relaxed text-slate-400">
                                {{ activity.description }}
                            </p>
                            <p class="mt-1 text-[11px] text-slate-400">发布人：{{ activity.teacher_name }}</p>
                        </button>
                    </div>
                    <p v-if="activityLocked" class="mt-3 flex items-center gap-1.5 text-xs text-brand-700">
                        <Lock class="h-3.5 w-3.5" />
                        已选择“{{ chosenActivity?.title }}”，活动信息已锁定，再次点击可取消选择。
                    </p>
                </Card>

                <Card
                    title="选择类别"
                    :description="activityLocked ? '已选择辅导员活动，类别由活动确定，无需手动选择' : '根据活动级别选择对应类别，扣分类别请谨慎选择'"
                >
                    <div v-if="categories.length" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <button
                            v-for="category in categories"
                            :key="category.id"
                            type="button"
                            :disabled="activityLocked"
                            :class="[
                                'relative rounded-xl border p-4 text-left transition',
                                activityLocked
                                    ? 'cursor-not-allowed border-slate-200 bg-slate-50 opacity-70'
                                    : form.category_id === category.id
                                        ? 'border-brand-500 bg-brand-50/40 ring-2 ring-brand-500/15'
                                        : 'border-slate-200 hover:border-slate-300 hover:bg-slate-50/60',
                            ]"
                            @click="selectCategory(category)"
                        >
                            <span
                                v-if="form.category_id === category.id"
                                class="absolute right-3 top-3 flex h-5 w-5 items-center justify-center rounded-full bg-brand-600 text-white"
                            >
                                <Check class="h-3 w-3" />
                            </span>
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-slate-800">{{ category.name }}</span>
                                <Badge :status="category.type" />
                                <span v-if="category.code === 'volunteer' && !availablePrograms.length" class="rounded-full bg-rose-100 px-2 py-0.5 text-[11px] font-medium text-rose-600">
                                    暂无可申请项目
                                </span>
                            </div>
                            <p class="mt-1.5 text-xs leading-relaxed text-slate-500">{{ category.description || '暂无说明' }}</p>
                            <p v-if="category.code === 'volunteer'" class="mt-2 text-[11px] text-amber-600">
                                <template v-if="volunteerPrograms.length">
                                    共 {{ volunteerPrograms.length }} 个志愿服务项目 · 本学期可申请 {{ availablePrograms.length }} 个，按项目独立计次加分
                                </template>
                                <template v-else>暂无可申请的志愿服务项目，请联系管理员</template>
                            </p>
                            <p v-else class="mt-2 text-[11px] text-slate-400">
                                <span v-if="category.default_score">参考分值 {{ category.default_score }} 分</span>
                                <span v-if="category.max_score"> · 单次上限 {{ category.max_score }} 分</span>
                                <span v-if="!category.default_score && !category.max_score">分值由学生填写，管理员审核时核定</span>
                            </p>
                        </button>
                    </div>
                    <p v-else class="text-sm text-slate-500">暂无可申请的类别，请联系管理员。</p>
                    <p v-if="form.errors.category_id" class="mt-2 text-xs text-rose-600">{{ form.errors.category_id }}</p>
                </Card>

                <Card title="申请信息">
                    <div class="space-y-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field
                                label="活动名称"
                                :error="form.errors.activity_name"
                                required
                                :hint="activityLocked ? '由辅导员发布的活动自动填写，不能修改' : '请填写参加的具体活动或事项'"
                            >
                                <input
                                    v-model="form.activity_name"
                                    type="text"
                                    maxlength="200"
                                    placeholder="例如：2026 年校级暑期社会实践"
                                    class="input"
                                    :readonly="activityLocked"
                                    :class="activityLocked ? 'cursor-not-allowed bg-slate-50 text-slate-500' : ''"
                                />
                            </Field>

                            <Field
                                label="申请日期"
                                :error="form.errors.applied_on"
                                required
                                :hint="activityLocked ? '活动日期由辅导员设置' : '精确到日期'"
                            >
                                <input
                                    v-model="form.applied_on"
                                    type="date"
                                    :max="today"
                                    class="input"
                                    :disabled="activityLocked"
                                    :class="activityLocked ? 'cursor-not-allowed bg-slate-50 text-slate-500' : ''"
                                />
                            </Field>
                        </div>

                        <Field
                            v-if="!isVolunteerSelected"
                            label="申请分值"
                            :error="form.errors.score"
                            required
                            :hint="activityLocked ? '活动分值由辅导员设置，不能修改' : (selected?.max_score ? `该类别单次最多 ${selected.max_score} 分` : '支持 0.5 分，如 5 或 4.5')"
                        >
                            <div class="relative">
                                <input
                                    v-model="form.score"
                                    type="number"
                                    min="0.5"
                                    step="0.5"
                                    inputmode="decimal"
                                    placeholder="例如 5 或 4.5"
                                    class="input !pr-10"
                                    :readonly="activityLocked"
                                    :class="activityLocked ? 'cursor-not-allowed bg-slate-50 text-slate-500' : ''"
                                />
                                <span class="absolute right-3.5 top-1/2 -translate-y-1/2 text-xs text-slate-400">分</span>
                            </div>
                        </Field>

                        <template v-else>
                            <Field label="志愿服务项目" :error="form.errors.volunteer_program_id" required hint="选择本次参加的志愿服务项目，每个项目独立计次">
                                <select v-model="form.volunteer_program_id" class="input" @change="onProgramChange">
                                    <option value="">请选择志愿服务项目</option>
                                    <option
                                        v-for="program in volunteerPrograms"
                                        :key="program.id"
                                        :value="program.id"
                                        :disabled="program.limit_reached"
                                    >
                                        {{ program.name }}（完成 {{ program.required_count }} 次加 {{ program.bonus_score }} 分）{{ program.limit_reached ? ' · 已达上限' : '' }}
                                    </option>
                                </select>
                            </Field>

                            <div class="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-3 text-xs leading-relaxed text-amber-700">
                                <template v-if="selectedVolunteerProgram">
                                    <p class="font-medium">「{{ selectedVolunteerProgram.name }}」：本次申请计 0 分，完成 {{ selectedVolunteerProgram.required_count }} 次后系统自动加 {{ selectedVolunteerProgram.bonus_score }} 分。</p>
                                    <p class="mt-1">
                                        本学期已通过 {{ selectedVolunteerProgram.approved_count }}/{{ selectedVolunteerProgram.required_count }} 次
                                        <span v-if="selectedVolunteerProgram.limit_reached"> · 已达上限，不可再申请该项目</span>
                                        <span v-else> · 还需 {{ selectedVolunteerProgram.required_count - selectedVolunteerProgram.approved_count }} 次</span>
                                    </p>
                                </template>
                                <p v-else-if="!volunteerPrograms.length">暂无可申请的志愿服务项目，请联系管理员在类别管理中维护。</p>
                                <p v-else>请选择志愿服务项目；每个项目独立计次，完成设定次数后自动加分，新学期重新计次。</p>
                            </div>
                        </template>

                        <Field label="申请说明" :error="form.errors.description" required hint="请补充活动时间及本人参与情况">
                            <textarea
                                v-model="form.description"
                                rows="4"
                                maxlength="500"
                                placeholder="例如：参加 2026 年校级暑期社会实践，担任小组负责人，完成全部任务。"
                                class="input resize-none"
                            />
                            <p class="mt-1 text-right text-[11px] text-slate-400">{{ form.description.length }} / 500</p>
                        </Field>

                        <Field label="证明材料" :error="form.errors.evidence || form.errors['evidence.0']" required hint="上传 1–3 张 JPG、PNG、WebP 图片，单张不超过 10MB">
                            <FileInput
                                accept=".jpg,.jpeg,.png,.webp"
                                hint="点击选择证明材料（最少 1 张，最多 3 张）"
                                multiple
                                @change="form.evidence = $event"
                            />
                        </Field>
                    </div>
                </Card>
            </div>

            <div class="space-y-4">
                <Card title="提交信息">
                    <dl class="space-y-3 text-sm">
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">申请人</dt>
                            <dd class="font-medium text-slate-800">{{ page.props.auth.user.name }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">学号</dt>
                            <dd class="text-slate-700">{{ page.props.auth.user.student_id }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">班级</dt>
                            <dd class="text-slate-700">{{ page.props.auth.user.class_name || '—' }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">学年</dt>
                            <dd class="flex items-center gap-1.5 font-medium text-slate-800">
                                <CalendarRange class="h-3.5 w-3.5 text-slate-400" />
                                {{ currentSemester?.name ?? '未设置' }}
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">类别</dt>
                            <dd class="font-medium text-slate-800">{{ selected?.name ?? '未选择' }}</dd>
                        </div>
                        <div v-if="isVolunteerSelected" class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">志愿服务项目</dt>
                            <dd class="max-w-[65%] truncate text-right font-medium text-slate-800">{{ selectedVolunteerProgram?.name ?? '未选择' }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">活动名称</dt>
                            <dd class="max-w-[65%] truncate text-right font-medium text-slate-800">{{ form.activity_name || '未填写' }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">申请日期</dt>
                            <dd class="font-medium text-slate-800">{{ form.applied_on || '未填写' }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <dt class="text-slate-500">申请分值</dt>
                            <dd class="text-lg font-semibold text-slate-900">{{ isVolunteerSelected ? 0 : (form.score || 0) }} 分</dd>
                        </div>
                    </dl>

                    <div class="mt-4 rounded-xl bg-slate-50 px-3.5 py-3 text-xs leading-relaxed text-slate-500">
                        <p class="flex items-start gap-1.5">
                            <Info class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            提交后可在“我的申请”中撤回；管理员审核通过后将自动计入当前学期德育分。
                        </p>
                    </div>

                    <Button
                        type="submit"
                        block
                        size="lg"
                        class="mt-4"
                        :loading="form.processing"
                        :disabled="!currentSemester || !form.category_id || (isVolunteerSelected && !form.volunteer_program_id)"
                    >
                        提交申请
                    </Button>
                </Card>
            </div>
        </form>
    </AuthenticatedLayout>
</template>
