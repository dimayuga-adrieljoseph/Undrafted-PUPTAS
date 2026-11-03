<script setup>
import { ref, computed, onMounted, onBeforeUnmount, watch } from "vue";
import { Head } from "@inertiajs/vue3";
import EnrollmentReasonModal from "@/Components/EnrollmentReasonModal.vue";
import ChangesConfirmationModal from "@/Components/ChangesConfirmationModal.vue";

import {
    Chart as ChartJS,
    LineController,
    LineElement,
    CategoryScale,
    LinearScale,
    PointElement,
    Tooltip,
    Title,
    Legend,
} from "chart.js";

ChartJS.register(
    LineController,
    LineElement,
    CategoryScale,
    LinearScale,
    PointElement,
    Tooltip,
    Title,
    Legend
);

import { usePage } from "@inertiajs/vue3";
import { FontAwesomeIcon } from "@fortawesome/vue-fontawesome";
import { faBolt } from "@fortawesome/free-solid-svg-icons";
import RecordStaffLayout from "@/Layouts/RecordStaffLayout.vue";
import ImageViewer from "@/Components/ImageViewer.vue";

import { useMaskingState } from "@/Composables/useMaskingState";

const currentPage = ref(1);
const itemsPerPage = 10;
const sortKey = ref("lastname"); // default to lastname
const statusFilter = ref("");
const sortAsc = ref(true);
const showStatusDropdown = ref(false);
const filterDropdownRef = ref(null);
const autoRefreshTimer = ref(null);
const POLL_INTERVAL_MS = 10000;

const page = usePage();
const users = ref(page.props.users || []);
const { isUnmasked } = useMaskingState();

const props = defineProps({
    user: Object,
    // Admin/superadmin pass '/admin/records'; registrar gets the default
    baseUrl: {
        type: String,
        default: '/record-dashboard',
    },
});

//const users = ref([]);
const selectedUser = ref(null);
const isLoading = ref(true);
const errorMessage = ref("");
const searchQuery = ref("");
const selectedUserFiles = ref({});
const selectedProgramId = ref("");
const snackbar = ref({
    visible: false,
    message: "",
    type: "info",
});

let snackbarTimer = null;
const showSnackbar = (msg, type = "info", duration = 5000) => {
    clearTimeout(snackbarTimer);
    snackbar.value.message = msg;
    snackbar.value.type = type;
    snackbar.value.visible = true;
    snackbarTimer = setTimeout(() => {
        snackbar.value.visible = false;
    }, duration);
};

const chartData = {
    labels: ["Jan", "Feb", "Mar", "Apr", "May", "Jun"],
    datasets: [
        {
            label: "Submitted",
            data: [5, 20, 35, 50, 70, 90],
            borderColor: "#2563EB",
            backgroundColor: "rgba(37, 99, 235, 0.2)",
            tension: 0.4,
        },
        {
            label: "Accepted",
            data: [2, 10, 15, 25, 40, 60],
            borderColor: "#10B981",
            backgroundColor: "rgba(16, 185, 129, 0.2)",
            tension: 0.4,
        },
    ],
};

const getStatusText = (user) => {
    switch (user.pipeline_status) {
        case 'for_evaluation':       return 'For Evaluation';
        case 'evaluation_returned':  return 'Returned for Revision';
        case 'evaluation_passed':    return 'Evaluation Passed';
        case 'for_interview':        return 'For Interview';
        case 'interview_returned':   return 'Returned for Revision';
        case 'interview_passed':     return 'Interview Passed';
        case 'interview_transferred':return 'Course Transferred';
        case 'for_medical':          return 'For Medical';
        case 'medical_cleared':      return 'Medical Cleared';
        case 'medical_rejected':     return 'Medical Rejected';
        case 'for_records':          return 'For Records';
        case 'officially_enrolled':  return 'Enrolled';
        case 'rejected':             return 'Rejected';
        default:                     return 'Unknown';
    }
};

const getStatusClass = (user) => {
    const ps = typeof user === 'object' && user.pipeline_status ? user.pipeline_status : user;
    switch (ps) {
        case 'for_evaluation':        return 'bg-yellow-100 text-yellow-700';
        case 'evaluation_returned':   return 'bg-red-100 text-red-700';
        case 'evaluation_passed':     return 'bg-green-100 text-green-700';
        case 'for_interview':         return 'bg-yellow-100 text-yellow-700';
        case 'interview_returned':    return 'bg-red-100 text-red-700';
        case 'interview_passed':      return 'bg-green-100 text-green-700';
        case 'interview_transferred': return 'bg-purple-100 text-purple-700';
        case 'for_medical':           return 'bg-blue-100 text-blue-700';
        case 'medical_cleared':       return 'bg-teal-100 text-teal-700';
        case 'medical_rejected':      return 'bg-red-100 text-red-700';
        case 'for_records':           return 'bg-indigo-100 text-indigo-700';
        case 'officially_enrolled':   return 'bg-green-100 text-green-700 font-semibold';
        case 'rejected':              return 'bg-red-100 text-red-700';
        default:                      return 'bg-gray-100 text-gray-600';
    }
};

const fetchUsers = async () => {
    try {
        const queryParts = [];
        if (isUnmasked.value) {
            queryParts.push('unmask=1');
        }
        if (searchQuery.value.trim()) {
            queryParts.push(`search=${encodeURIComponent(searchQuery.value.trim())}`);
        }
        const queryStr = queryParts.length ? (props.baseUrl.includes('?') ? '&' : '?') + queryParts.join('&') : '';
        const response = await fetch(`${props.baseUrl}/applicants${queryStr}`, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
        });
        if (!response.ok) throw new Error("Failed to fetch users");
        users.value = await response.json();
    } catch (error) {
        errorMessage.value = error.message;
    } finally {
        isLoading.value = false;
    }
};

let searchDebounce = null;
watch(searchQuery, () => {
    clearTimeout(searchDebounce);
    searchDebounce = setTimeout(() => {
        fetchUsers();
    }, 300);
});

watch(isUnmasked, () => {
    fetchUsers();
});

const handleOutsideClick = (e) => {
    if (filterDropdownRef.value && !filterDropdownRef.value.contains(e.target)) {
        showStatusDropdown.value = false;
    }
};

const refreshApplicants = async () => {
    await fetchUsers();

    if (!selectedUser.value) {
        return;
    }

    const existsInQueue = users.value.some((u) => String(u.id) === String(selectedUser.value.id));
    if (!existsInQueue) {
        closeUserCard();
    }
};

onMounted(() => {
    fetchUsers();
    fetchPrograms();
    document.addEventListener('click', handleOutsideClick);
    autoRefreshTimer.value = setInterval(refreshApplicants, POLL_INTERVAL_MS);
    window.Echo?.private('applicant-queue.records').listen('ApplicantQueueUpdated', () => fetchUsers());
});

onBeforeUnmount(() => {
    document.removeEventListener('click', handleOutsideClick);
    if (autoRefreshTimer.value) {
        clearInterval(autoRefreshTimer.value);
        autoRefreshTimer.value = null;
    }
    window.Echo?.leave('applicant-queue.records');
});

const filteredUsers = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    return users.value
        .filter((u) => {
            let matchesSearch = true;
            if (q && isUnmasked.value) {
                const fullName = `${u.firstname} ${u.lastname}`.toLowerCase();
                matchesSearch = fullName.includes(q) || (u.email || "").toLowerCase().includes(q);
            }
            // Default: only show for_records and officially_enrolled
            // When a specific status filter is selected, honour it (must still be one of the two)
            const allowedStatuses = ['for_records', 'officially_enrolled'];
            const matchesStatus = statusFilter.value
                ? u.pipeline_status === statusFilter.value
                : allowedStatuses.includes(u.pipeline_status);
            return matchesSearch && matchesStatus;
        })
        .sort((a, b) => {
            let aVal, bVal;
            
            if (sortKey.value === 'program.name') {
                aVal = (a.program?.name || "").toString().toLowerCase();
                bVal = (b.program?.name || "").toString().toLowerCase();
            } else {
                aVal = (a[sortKey.value] || "").toString().toLowerCase();
                bVal = (b[sortKey.value] || "").toString().toLowerCase();
            }
            
            return sortAsc.value
                ? aVal.localeCompare(bVal)
                : bVal.localeCompare(aVal);
        });
});

const displayedUsers = computed(() => {
    if (searchQuery.value.trim()) return filteredUsers.value;
    return users.value.slice(0, 4);
});

const selectUser = async (user) => {
    try {
        const response = await axios.get(
            `${props.baseUrl}/application/${user.id}`
        );

        selectedUser.value = {
            ...user,
            ...response.data.user,
            application: {
                ...response.data.user.application,
                processes: response.data.user.application?.processes || [],
                program: response.data.user.application?.program || null,
            },
            grades: response.data.user.grades || null,
        };

        selectedUserFiles.value = response.data.uploadedFiles || {};

        // ✅ Add this line to load programs into the dropdown
        await fetchPrograms();
    } catch (error) {
        console.error("Failed to fetch user data:", error);
        selectedUserFiles.value = {};
        selectedUser.value = null;
    }
};

const closeUserCard = () => {
    selectedUser.value = null;
};

const formatFileKey = (key) => {
    const map = {
        file10Front: 'Grade 10 Report Front',
        file10: 'Grade 10 Report Back',
        file11Front: "Grade 11 Report Front",
        file11: "Grade 11 Report Back",
        file12Front: "Grade 12 Report Front",
        file12: "Grade 12 Report Back",
        schoolId: "School ID",
        nonEnrollCert: "Certificate of Non-Enrollment",
        fileCorFront: "COR Front",
        fileCorBack: "COR Back",
        psa: "PSA Birth Certificate",
        goodMoral: "Good Moral Certificate",
        underOath: "Under Oath Document",
        photo2x2: "2x2 Photo",
    };
    return map[key] || key;
};

const getFileUrl = (file) => (typeof file === "string" ? file : file?.url || "");

const hasImagePreview = (file) =>
    Boolean(getFileUrl(file)) && (typeof file === "string" || file?.isImage !== false);

const previewImage = ref(null);
const previewAlt = ref("Document preview");
const showImageModal = ref(false);

const openImageModal = (file, label = "") => {
    const src = getFileUrl(file);
    if (!src || !hasImagePreview(file)) {
        return;
    }

    previewImage.value = src;
    previewAlt.value = label || file?.original_name || "Document preview";
    showImageModal.value = true;
};

const closeImageModal = () => {
    showImageModal.value = false;
    previewImage.value = null;
    previewAlt.value = "Document preview";
};

const isEvaluating = ref(false);
const filesToReturn = ref({});

const returnNote = ref("");

const startEvaluation = () => {
    isEvaluating.value = true;
    filesToReturn.value = [];
    returnNote.value = "";
};

const cancelEvaluation = () => {
    isEvaluating.value = false;
    filesToReturn.value = [];
    returnNote.value = "";
};

const submitReturn = async () => {
    const selected = Object.keys(filesToReturn.value).filter(
        (k) => filesToReturn.value[k]
    );
    if (selected.length === 0 || !returnNote.value.trim()) {
        alert("Please select files and enter a return note.");
        return;
    }

    try {
        await axios.post(
            `${props.baseUrl}/return-files/${selectedUser.value.id}`,
            {
                files: selected,
                note: returnNote.value.trim(),
            }
        );

        alert("Files returned and application status logged.");

        isEvaluating.value = false;
        filesToReturn.value = {};
        returnNote.value = "";

        // ✅ Refetch updated user list & status counts
        await fetchUsers();
        await selectUser(selectedUser.value);
    } catch (error) {
        console.error(error);
        alert("Return failed.");
    }
};

const capitalize = (str) =>
    typeof str === "string" ? str.charAt(0).toUpperCase() + str.slice(1) : "";

const formatDate = (date) => {
    const d = new Date(date);
    return d.toLocaleString(); // or .toLocaleDateString() if you prefer
};

const formatStage = (stage) => {
    if (!stage) return 'Unknown Stage';
    return stage.split('_').map(word => word.charAt(0).toUpperCase() + word.slice(1)).join(' ');
};

// Reason Modal for Tag / Untag
const showReasonModal = ref(false);
const reasonModalAction = ref('tag');
const isReasonSubmitting = ref(false);
const reasonErrorMessage = ref('');

// ── Start Review (records stage) ───────────────────────────────────────────
const isStartingReview   = ref(false);
const isCancellingReview = ref(false);
const showCancelReviewModal = ref(false);

const hasStartedReview = computed(() => {
    if (!selectedUser.value?.application?.processes) return false;
    const p = selectedUser.value.application.processes.find(x => x.stage === 'records');
    return p && !!p.started_at;
});

const reviewStartTime = computed(() => {
    const p = selectedUser.value?.application?.processes?.find(x => x.stage === 'records');
    return p?.started_at || null;
});

const isEnrollmentCompleted = computed(() =>
    selectedUser.value?.application?.enrollment_status === 'officially_enrolled'
);

const startReview = async () => {
    if (!selectedUser.value?.id) return;
    isStartingReview.value = true;
    try {
        const res = await axios.post(`${props.baseUrl}/start-review/${selectedUser.value.id}`);
        const processes = selectedUser.value.application.processes || [];
        const idx = processes.findIndex(p => p.stage === 'records');
        if (idx !== -1) {
            selectedUser.value = {
                ...selectedUser.value,
                application: {
                    ...selectedUser.value.application,
                    processes: processes.map((p, i) => i === idx ? { ...p, started_at: res.data.started_at } : p),
                },
            };
        } else {
            await selectUser(selectedUser.value);
        }
    } catch (e) {
        if (e.response?.status === 409) {
            await selectUser(selectedUser.value);
        } else {
            console.error('Failed to start review:', e);
        }
    } finally {
        isStartingReview.value = false;
    }
};

const cancelRecordsReview = () => { showCancelReviewModal.value = true; };

const confirmCancelReview = async () => {
    if (!selectedUser.value?.id) return;
    isCancellingReview.value = true;
    try {
        await axios.post(`${props.baseUrl}/cancel-review/${selectedUser.value.id}`);
        const processes = selectedUser.value.application.processes || [];
        const idx = processes.findIndex(p => p.stage === 'records');
        if (idx !== -1) {
            selectedUser.value = {
                ...selectedUser.value,
                application: {
                    ...selectedUser.value.application,
                    processes: processes.map((p, i) => i === idx ? { ...p, started_at: null, reviewed_by: null } : p),
                },
            };
        }
        showCancelReviewModal.value = false;
    } catch (e) {
        console.error('Failed to cancel review:', e);
    } finally {
        isCancellingReview.value = false;
    }
};

const openTagModal = () => {
    reasonModalAction.value = 'tag';
    reasonErrorMessage.value = '';
    showReasonModal.value = true;
};

const openUntagModal = () => {
    reasonModalAction.value = 'untag';
    reasonErrorMessage.value = '';
    showReasonModal.value = true;
};

const handleReasonConfirm = async (reason) => {
    if (!selectedUser.value?.id) return;
    isReasonSubmitting.value = true;
    reasonErrorMessage.value = '';

    if (reasonModalAction.value === 'tag') {
        try {
            const response = await axios.post(`${props.baseUrl}/tag/${selectedUser.value.id}`, { reason });
            showSnackbar("Tagged as Enrolled.");
            showReasonModal.value = false;

            // Update the selected user's enrollment status immediately in the UI
            if (selectedUser.value?.application) {
                selectedUser.value.application.enrollment_status = response.data.enrollment_status || 'officially_enrolled';
                selectedUser.value.enrollment_status = response.data.enrollment_status || 'officially_enrolled';
            }

            // Also update in the users list
            const idx = users.value.findIndex(u => u.id === selectedUser.value.id);
            if (idx !== -1) {
                users.value[idx] = {
                    ...users.value[idx],
                    enrollment_status: response.data.enrollment_status || 'officially_enrolled',
                    application: {
                        ...users.value[idx].application,
                        enrollment_status: response.data.enrollment_status || 'officially_enrolled',
                    }
                };
            }

            await fetchUsers();
        } catch (e) {
            console.error("Tag failed:", e);
            const msg = e.response?.data?.message ||
                e.response?.data?.errors?.reason?.[0] ||
                "Failed to tag application due to an unexpected error.";
            reasonErrorMessage.value = msg;
            showSnackbar(msg, "error");
            if ([400, 409, 422].includes(e.response?.status)) {
                showReasonModal.value = false;
                await fetchUsers();
                if (selectedUser.value?.id) {
                    await selectUser({ id: selectedUser.value.id, ...selectedUser.value });
                }
            }
        } finally {
            isReasonSubmitting.value = false;
        }
    } else {
        try {
            await axios.post(`${props.baseUrl}/untag/${selectedUser.value.id}`, { reason });
            showSnackbar("Reverted to temporary enrolled.");
            showReasonModal.value = false;
            selectedUser.value = null;
            await fetchUsers();
        } catch (e) {
            console.error("Untag failed:", e);
            const msg = e.response?.data?.message ||
                e.response?.data?.errors?.reason?.[0] ||
                "Failed to untag application due to an unexpected error.";
            reasonErrorMessage.value = msg;
            showSnackbar(msg, "error");
            if ([400, 409, 422].includes(e.response?.status)) {
                showReasonModal.value = false;
                await fetchUsers();
                if (selectedUser.value?.id) {
                    await selectUser({ id: selectedUser.value.id, ...selectedUser.value });
                }
            }
        } finally {
            isReasonSubmitting.value = false;
        }
    }
};

const transferApplication = async () => {
    try {
        await axios.post(
            `/interviewer-dashboard/transfer/${selectedUser.value.id}`,
            {
                program_id: selectedProgramId.value,
            }
        );
        alert("Applicant transferred successfully!");
        selectedUser.value = null;
        selectedProgramId.value = "";
        fetchUsers();
    } catch (e) {
        console.error("Transfer failed", e);

        const msg = e.response?.data?.message ||
            e.response?.data?.errors?.program_id?.[0] ||
            "Transfer failed due to an unexpected error.";
        showSnackbar(msg, "error");
        if ([400, 409, 422].includes(e.response?.status)) {
            await fetchUsers();
            if (selectedUser.value?.id) {
                await selectUser({ id: selectedUser.value.id, ...selectedUser.value });
            }
        }
    }
};

const availablePrograms = ref([]);

const fetchPrograms = async () => {
    try {
        const response = await axios.get(`${props.baseUrl}/programs`);
        availablePrograms.value = response.data.programs;
    } catch (e) {
        console.error("Failed to load programs", e);
    }
};

const totalPages = computed(() =>
    Math.ceil(filteredUsers.value.length / itemsPerPage)
);

const paginatedUsers = computed(() => {
    const start = (currentPage.value - 1) * itemsPerPage;
    return filteredUsers.value.slice(start, start + itemsPerPage);
});

// Reset page when filters/search change
watch([searchQuery, statusFilter, sortKey, sortAsc], () => {
    currentPage.value = 1;
});

const sortBy = (key) => {
    if (sortKey.value === key) {
        sortAsc.value = !sortAsc.value;
    } else {
        sortKey.value = key;
        sortAsc.value = true;
    }
};

const clearFilters = () => {
    searchQuery.value = "";
    statusFilter.value = "";
    sortKey.value = "lastname";
    sortAsc.value = true;
    currentPage.value = 1;
    showStatusDropdown.value = false;
};
</script>

<template>
    <Head title="All Records Applications" />
    <RecordStaffLayout>

        <!-- Page Header -->
        <div class="mb-5">
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Records Applications</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-0.5">
                Browse and manage applicants at the records stage.
            </p>
        </div>

        <!-- Filters & Controls card -->
        <div class="bg-white rounded-2xl shadow-lg p-6 mb-6 dark:bg-gray-800">
            <div class="flex flex-wrap items-center justify-between gap-y-2 mb-4">
                <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-200">Filters &amp; Controls</h2>
                <span class="px-3 py-1 bg-gray-100 text-gray-700 rounded-full text-sm font-medium dark:bg-gray-700 dark:text-gray-300">
                    {{ filteredUsers.length }} applicants
                </span>
            </div>

            <!-- Search -->
            <div class="relative mb-3">
                <svg class="absolute left-3 top-1/2 -translate-y-1/2 h-5 w-5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                </svg>
                <input
                    v-model="searchQuery"
                    type="text"
                    placeholder="Search by name..."
                    class="w-full pl-10 pr-4 py-2.5 border border-gray-300 dark:border-gray-600 rounded-xl bg-white dark:bg-gray-900 text-sm text-gray-900 dark:text-white focus:ring-2 focus:ring-[#9E122C] focus:border-transparent placeholder-gray-400"
                />
            </div>

            <!-- Filter row -->
            <div class="flex flex-wrap gap-2">
                <!-- Status filter -->
                <select
                    v-model="statusFilter"
                    class="flex-1 min-w-[160px] px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-xl bg-white dark:bg-gray-900 text-sm text-gray-700 dark:text-gray-300 focus:ring-2 focus:ring-[#9E122C] dark:text-white"
                >
                    <option value="">All Status</option>
                    <option value="for_records">In Progress</option>
                    <option value="officially_enrolled">Enrolled</option>
                </select>

                <!-- Sort key -->
                <select
                    v-model="sortKey"
                    class="flex-1 min-w-[160px] px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-xl bg-white dark:bg-gray-900 text-sm text-gray-700 dark:text-gray-300 focus:ring-2 focus:ring-[#9E122C] dark:text-white"
                >
                    <option value="lastname">Sort: Last Name</option>
                    <option value="firstname">Sort: First Name</option>
                    <option value="program.name">Sort: Course</option>
                    <option value="status">Sort: Status</option>
                </select>

                <!-- Sort order -->
                <button
                    @click="sortAsc = !sortAsc"
                    class="inline-flex items-center gap-2 px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-xl text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 transition"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path v-if="sortAsc" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4h13M3 8h9m-9 4h6m4 0l4-4m0 0l4 4m-4-4v12" />
                        <path v-else stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4h13M3 8h9m-9 4h6m4 0l4 4m0 0l4-4m-4 4V4" />
                    </svg>
                    {{ sortAsc ? 'Ascending' : 'Descending' }}
                </button>

                <!-- Clear filters -->
                <button
                    @click="clearFilters"
                    class="inline-flex items-center gap-1.5 px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-xl text-sm font-medium text-gray-500 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 transition"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                    Clear
                </button>
            </div>
        </div>

        <!-- Loading / Error -->
        <div v-if="isLoading" class="py-12 text-center text-gray-500 dark:text-gray-400">Loading applicants…</div>
        <div v-else-if="errorMessage" class="py-8 text-center text-red-600 dark:text-red-400">Error: {{ errorMessage }}</div>

        <!-- Table card -->
        <div v-else class="bg-white rounded-2xl shadow-lg overflow-hidden dark:bg-gray-800">

            <!-- Table card header -->
            <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-xl font-semibold text-gray-900 dark:text-gray-200">Applicants</h2>
                    <div class="text-sm text-gray-600 dark:text-gray-400">
                        Page {{ currentPage }} of {{ totalPages || 1 }}
                        &bull; Showing {{ paginatedUsers.length }} of {{ filteredUsers.length }} results
                    </div>
                </div>
            </div>

            <!-- Table -->
            <div class="overflow-x-auto">
                <table class="min-w-[600px] w-full divide-y divide-gray-200 dark:divide-gray-700 table-fixed">
                    <colgroup>
                        <col class="w-[40%]" />
                        <col class="w-[30%]" />
                        <col class="w-[30%]" />
                    </colgroup>
                    <thead class="bg-gray-50 dark:bg-gray-900">
                        <tr>
                            <th
                                class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider dark:text-gray-400 cursor-pointer hover:text-[#9E122C] dark:hover:text-[#e05070] select-none"
                                @click="sortBy('lastname')"
                            >
                                Name
                                <span v-if="sortKey === 'lastname'" class="ml-1 text-[#9E122C] dark:text-[#e05070]">{{ sortAsc ? '↑' : '↓' }}</span>
                            </th>
                            <th
                                class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider dark:text-gray-400 cursor-pointer hover:text-[#9E122C] dark:hover:text-[#e05070] select-none"
                                @click="sortBy('program.name')"
                            >
                                Course
                                <span v-if="sortKey === 'program.name'" class="ml-1 text-[#9E122C] dark:text-[#e05070]">{{ sortAsc ? '↑' : '↓' }}</span>
                            </th>
                            <th
                                class="px-4 py-3 text-left text-xs font-semibold text-gray-700 uppercase tracking-wider dark:text-gray-400 cursor-pointer hover:text-[#9E122C] dark:hover:text-[#e05070] select-none"
                                @click="sortBy('status')"
                            >
                                Status
                                <span v-if="sortKey === 'status'" class="ml-1 text-[#9E122C] dark:text-[#e05070]">{{ sortAsc ? '↑' : '↓' }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200 dark:bg-gray-800 dark:divide-gray-700">
                        <!-- Empty state -->
                        <tr v-if="paginatedUsers.length === 0" class="bg-gray-50 dark:bg-gray-900">
                            <td colspan="3" class="px-6 py-12 text-center">
                                <div class="flex flex-col items-center justify-center gap-3">
                                    <svg class="h-12 w-12 text-gray-400 dark:text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z" />
                                    </svg>
                                    <p class="text-lg font-medium text-gray-900 dark:text-gray-200">No applicants found</p>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Try adjusting your search or status filter.</p>
                                </div>
                            </td>
                        </tr>
                        <!-- Rows -->
                        <tr
                            v-for="user in paginatedUsers"
                            :key="user.id"
                            @click="selectUser(user)"
                            class="group hover:bg-gray-50 dark:hover:bg-gray-900 transition cursor-pointer"
                            v-else
                        >
                            <td class="px-4 py-3">
                                <div class="font-medium text-sm text-gray-900 dark:text-gray-200 truncate">
                                    {{ user.lastname || '' }}{{ user.lastname && user.firstname ? ', ' : '' }}{{ user.firstname || user.email || '—' }}
                                </div>
                                <div class="text-xs text-gray-500 dark:text-gray-400 truncate">{{ user.email }}</div>
                            </td>
                            <td class="px-4 py-3">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800 dark:bg-blue-800/40 dark:text-blue-300">
                                    {{ user.program?.code || user.program?.name || '—' }}
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    :class="getStatusClass(user)"
                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                                >
                                    {{ getStatusText(user) }}
                                </span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <div class="px-6 py-4 border-t border-gray-200 dark:border-gray-700">
                <div class="flex flex-col sm:flex-row items-center justify-between gap-3">
                    <div class="text-sm text-gray-700 dark:text-gray-400">
                        <span v-if="!filteredUsers.length">Showing 0 to 0 of 0 results</span>
                        <span v-else>
                            Showing {{ (currentPage - 1) * itemsPerPage + 1 }}
                            to {{ Math.min(currentPage * itemsPerPage, filteredUsers.length) }}
                            of {{ filteredUsers.length }} results
                        </span>
                    </div>
                    <div class="flex items-center space-x-2">
                        <button
                            :disabled="currentPage === 1"
                            @click.prevent="currentPage--"
                            class="inline-flex items-center px-4 py-2 border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed transition dark:border-gray-600 dark:text-gray-400 dark:hover:bg-gray-900"
                        >
                            <svg class="h-5 w-5 mr-1" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                            </svg>
                            Previous
                        </button>
                        <div class="flex items-center space-x-2 mx-2 text-sm text-gray-700 dark:text-gray-300">
                            <span>Page</span>
                            <input
                                type="number"
                                :value="currentPage"
                                min="1"
                                :max="totalPages || 1"
                                @change="currentPage = Math.max(1, Math.min($event.target.value, totalPages || 1))"
                                class="w-16 px-2 py-1 text-center border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-800 text-gray-900 dark:text-white focus:ring-2 focus:ring-[#9E122C] focus:border-transparent font-medium text-sm"
                            />
                            <span>of <span class="font-semibold">{{ totalPages || 1 }}</span></span>
                        </div>
                        <button
                            :disabled="currentPage === totalPages || totalPages === 0"
                            @click.prevent="currentPage++"
                            class="inline-flex items-center px-4 py-2 border border-gray-300 rounded-lg text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed transition dark:border-gray-600 dark:text-gray-400 dark:hover:bg-gray-900"
                        >
                            Next
                            <svg class="h-5 w-5 ml-1" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- User Details Modal -->
        <transition name="fade">
            <div
                v-if="selectedUser"
                class="fixed inset-0 z-50 flex items-start justify-center bg-black/50 backdrop-blur-sm p-4 sm:p-6 overflow-y-auto"
                @click.self="closeUserCard"
            >
                <div class="bg-white dark:bg-gray-900 rounded-2xl shadow-2xl w-full max-w-7xl my-4 sm:my-8 flex flex-col max-h-[calc(100vh-2rem)] sm:max-h-[calc(100vh-4rem)] overflow-hidden">

                    <!-- Modal Header -->
                    <div class="flex items-center justify-between px-4 sm:px-6 py-4 border-b border-gray-200 dark:border-gray-700 shrink-0">
                        <div class="flex items-center gap-3 min-w-0">
                            <div class="w-10 h-10 rounded-full bg-[#9E122C] text-white flex items-center justify-center text-lg font-bold shrink-0">
                                {{ (selectedUser.firstname || selectedUser.email || '?').charAt(0).toUpperCase() }}{{ (selectedUser.lastname || '').charAt(0).toUpperCase() }}
                            </div>
                            <div class="min-w-0">
                                <h2 class="text-base sm:text-lg font-semibold text-gray-900 dark:text-white truncate">
                                    {{ [selectedUser.firstname, selectedUser.middlename, selectedUser.lastname].filter(Boolean).join(' ') }}
                                </h2>
                                <p class="text-xs text-gray-500 dark:text-gray-400 truncate">
                                    {{ selectedUser.reference_number || 'No ref' }} · {{ selectedUser.email }}
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2 flex-shrink-0">
                            <span :class="getStatusClass(selectedUser)" class="hidden sm:inline px-3 py-1 rounded-full text-xs font-semibold">
                                {{ getStatusText(selectedUser) }}
                            </span>
                            <button @click="closeUserCard"
                                class="p-2 text-gray-400 hover:text-gray-600 dark:hover:text-gray-300 rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800 transition min-h-[44px] min-w-[44px]" aria-label="Close">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                    </div>

                    <!-- Modal Body: 2-column layout -->
                    <div class="flex-1 overflow-hidden px-4 sm:px-6 py-5 flex flex-col">
                        <div class="flex-1 min-h-0 grid grid-cols-1 lg:grid-cols-12 gap-6">

                            <!-- Left Column: Info & History -->
                            <div class="lg:col-span-7 space-y-5 overflow-y-auto pr-2 pb-4 min-h-0">

                                <!-- Personal Info -->
                                <div>
                                    <h4 class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">Personal Information</h4>
                                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                        <div class="p-3 bg-gray-50 dark:bg-gray-800/50 rounded-xl">
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mb-0.5">School</p>
                                            <p class="text-sm font-medium text-gray-900 dark:text-white truncate">{{ selectedUser.school || '—' }}</p>
                                        </div>
                                        <div class="p-3 bg-gray-50 dark:bg-gray-800/50 rounded-xl">
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mb-0.5">Strand</p>
                                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ selectedUser.strand || '—' }}</p>
                                        </div>
                                        <div class="p-3 bg-gray-50 dark:bg-gray-800/50 rounded-xl">
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mb-0.5">G12 1st Sem</p>
                                            <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ selectedUser.grades?.g12_first_sem ?? '—' }}</p>
                                        </div>
                                        <div class="p-3 bg-gray-50 dark:bg-gray-800/50 rounded-xl">
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mb-0.5">G12 2nd Sem</p>
                                            <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ selectedUser.grades?.g12_second_sem ?? '—' }}</p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Program Choices -->
                                <div>
                                    <h4 class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">Program</h4>
                                    <div class="p-3 rounded-xl border border-[#9E122C]/30 bg-[#9E122C]/5 dark:bg-[#9E122C]/10">
                                        <h4 class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">
                                            {{ selectedUser?.application?.enrollment_status === 'officially_enrolled' ? 'Enrolled In' : 'Temporarily Enrolled In' }}
                                        </h4>
                                        <p class="text-base font-semibold text-gray-900 dark:text-white">
                                            {{ selectedUser?.application?.program?.code }} – {{ selectedUser?.application?.program?.name }}
                                        </p>
                                    </div>
                                </div>

                                <!-- Academic Grades -->
                                <div v-if="selectedUser?.grades">
                                    <h4 class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">Academic Grades</h4>
                                    <div class="grid grid-cols-3 gap-3">
                                        <div class="p-4 bg-gray-50 dark:bg-gray-800/50 rounded-xl text-center">
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">Mathematics</p>
                                            <p class="text-2xl font-bold text-gray-900 dark:text-white">{{ selectedUser.grades?.mathematics ?? '—' }}</p>
                                        </div>
                                        <div class="p-4 bg-gray-50 dark:bg-gray-800/50 rounded-xl text-center">
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">Science</p>
                                            <p class="text-2xl font-bold text-gray-900 dark:text-white">{{ selectedUser.grades?.science ?? '—' }}</p>
                                        </div>
                                        <div class="p-4 bg-gray-50 dark:bg-gray-800/50 rounded-xl text-center">
                                            <p class="text-xs text-gray-500 dark:text-gray-400 mb-1">English</p>
                                            <p class="text-2xl font-bold text-gray-900 dark:text-white">{{ selectedUser.grades?.english ?? '—' }}</p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Application History -->
                                <div v-if="selectedUser?.application?.processes?.length">
                                    <h4 class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">Application History</h4>
                                    <div class="space-y-2">
                                        <div v-for="(process, index) in selectedUser.application.processes" :key="index"
                                            class="flex items-start gap-3 p-3 bg-gray-50 dark:bg-gray-800/50 rounded-xl">
                                            <div :class="[
                                                'w-2.5 h-2.5 rounded-full mt-1.5 shrink-0',
                                                process.status === 'completed' ? 'bg-green-500' :
                                                process.status === 'returned' ? 'bg-red-500' : 'bg-yellow-500'
                                            ]"></div>
                                            <div class="flex-1 min-w-0">
                                                <div class="flex justify-between items-start">
                                                    <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ formatStage(process.stage) }}</p>
                                                    <span :class="[
                                                        'px-2 py-0.5 rounded-full text-xs font-medium',
                                                        process.status === 'completed' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' :
                                                        process.status === 'returned' ? 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300' :
                                                        'bg-yellow-100 text-yellow-700 dark:bg-yellow-900/30 dark:text-yellow-300'
                                                    ]">{{ capitalize(process.status) }}</span>
                                                </div>
                                                <p v-if="process.notes" class="text-xs text-gray-500 dark:text-gray-400 mt-1 italic">{{ process.notes }}</p>
                                                <p class="text-xs text-gray-400 dark:text-gray-500 mt-1">{{ formatDate(process.created_at) }}</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Right Column: Actions & Documents -->
                            <div class="lg:col-span-5 space-y-5 overflow-y-auto pr-2 pb-4 min-h-0">

                                <!-- Enrollment Actions -->
                                <div class="p-4 bg-gray-50 dark:bg-gray-800/50 rounded-xl">
                                    <h4 class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">Enrollment Actions</h4>

                                    <!-- Start Review gate -->
                                    <div v-if="!isEnrollmentCompleted" class="mb-3">
                                        <div v-if="!hasStartedReview">
                                            <button
                                                @click="startReview"
                                                :disabled="isStartingReview"
                                                class="w-full px-4 py-2.5 bg-[#9E122C] hover:bg-[#800918] text-white text-sm font-medium rounded-lg transition flex items-center justify-center gap-2 disabled:opacity-50"
                                            >
                                                <svg v-if="isStartingReview" class="animate-spin h-4 w-4 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                                </svg>
                                                <svg v-else class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                                {{ isStartingReview ? 'Starting...' : 'Start Review' }}
                                            </button>
                                        </div>
                                        <div v-else class="flex items-center justify-between p-3 bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-300 rounded-lg text-sm border border-blue-200 dark:border-blue-800">
                                            <div class="flex items-center gap-2">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                Review in progress since {{ new Date(reviewStartTime).toLocaleTimeString() }}
                                            </div>
                                            <button @click="cancelRecordsReview" :disabled="isCancellingReview" class="text-xs font-semibold hover:underline text-red-600 dark:text-red-400 disabled:opacity-50">
                                                {{ isCancellingReview ? 'Cancelling...' : 'Cancel' }}
                                            </button>
                                        </div>
                                    </div>

                                    <div class="flex gap-2">
                                        <button
                                            v-if="selectedUser?.application?.enrollment_status !== 'officially_enrolled' && hasStartedReview"
                                            @click="openTagModal"
                                            class="flex-1 px-4 py-2.5 bg-green-600 hover:bg-green-700 text-white text-sm font-medium rounded-lg transition flex items-center justify-center gap-2">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" /></svg>
                                            Tag: Enrolled
                                        </button>
                                        <button
                                            v-if="selectedUser?.application?.enrollment_status === 'officially_enrolled'"
                                            @click="openUntagModal"
                                            class="flex-1 px-4 py-2.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-lg transition flex items-center justify-center gap-2">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                                            Untag
                                        </button>
                                    </div>
                                </div>

                                <!-- Uploaded Documents -->
                                <div>
                                    <h4 class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">Uploaded Documents</h4>
                                    <div class="grid grid-cols-2 gap-3">
                                        <div v-for="(file, key) in selectedUserFiles" :key="key"
                                            class="p-2 bg-gray-50 dark:bg-gray-800/50 rounded-xl border border-gray-100 dark:border-gray-700 overflow-hidden min-w-0">
                                            <div class="flex items-center gap-1.5 mb-1.5 min-w-0">
                                                <span class="text-xs font-medium text-gray-700 dark:text-gray-300 truncate">{{ formatFileKey(key) }}</span>
                                            </div>
                                            <img v-if="hasImagePreview(file)" :src="getFileUrl(file)" alt="Uploaded Document"
                                                class="w-full aspect-[4/3] object-cover rounded-lg cursor-pointer hover:opacity-80 transition"
                                                @click="openImageModal(file, formatFileKey(key))" />
                                            <div v-else class="w-full aspect-[4/3] flex items-center justify-center text-xs text-gray-400 dark:text-gray-500 bg-gray-200 dark:bg-gray-700 rounded-lg">
                                                No file
                                            </div>
                                        </div>
                                        <div v-if="!Object.keys(selectedUserFiles).length" class="col-span-2 text-center text-xs text-gray-400 dark:text-gray-500 py-4">
                                            No documents uploaded.
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </transition>
        <!-- Snackbar -->
        <Teleport to="body">
            <transition name="fade">
                <div
                    v-if="snackbar.visible"
                    class="fixed bottom-4 left-1/2 transform -translate-x-1/2 px-5 py-3 rounded-xl shadow-2xl z-[99999] text-white font-medium text-sm pointer-events-auto"
                    :class="snackbar.type === 'error' ? 'bg-red-600 dark:bg-red-700' : 'bg-gray-900 dark:bg-gray-800'"
                >
                    {{ snackbar.message }}
                </div>
            </transition>
        </Teleport>

        <!-- Document Image Viewer (zoom / pan / fit-to-viewport) -->
        <ImageViewer
            :show="showImageModal"
            :src="previewImage"
            :alt="previewAlt"
            @close="closeImageModal"
        />

        <!-- Reason Modal for Tag / Untag Enrollment -->
        <EnrollmentReasonModal
            :show="showReasonModal"
            :action-type="reasonModalAction"
            :applicant-name="selectedUser ? `${selectedUser.firstname || ''} ${selectedUser.lastname || ''}`.trim() : 'Applicant'"
            :loading="isReasonSubmitting"
            :error-message="reasonErrorMessage"
            @close="showReasonModal = false"
            @confirm="handleReasonConfirm"
        />

        <!-- Cancel Review Confirmation Modal -->
        <ChangesConfirmationModal
            :show="showCancelReviewModal"
            title="Cancel Review?"
            subtitle="This will clear the review start time. The applicant will remain in your queue."
            confirm-text="Yes, Cancel"
            cancel-text="Keep Reviewing"
            confirm-button-class="bg-red-600 hover:bg-red-700 text-white"
            :hide-table="true"
            :loading="isCancellingReview"
            @confirm="confirmCancelReview"
            @cancel="showCancelReviewModal = false"
        />
    </RecordStaffLayout>
</template>

<style scoped>
.fade-enter-active,
.fade-leave-active {
    transition: opacity 0.3s ease;
}
.fade-enter-from,
.fade-leave-to {
    opacity: 0;
}

.slide-fade-enter-active,
.slide-fade-leave-active {
    transition: all 0.3s ease;
}
.slide-fade-enter-from,
.slide-fade-leave-to {
    transform: translateX(100%);
    opacity: 0;
}
</style>
