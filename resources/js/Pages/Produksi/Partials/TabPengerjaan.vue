<style scoped>
.custom-scrollbar::-webkit-scrollbar { display: none; }
.custom-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }
</style>

<script setup>
import { ref, computed, watch } from 'vue';
import { useForm, router } from '@inertiajs/vue3';
import { alertStore } from '@/Utils/alertStore';
import { Clock, CheckCircle, Paperclip, UploadCloud, Printer, Inbox, Pencil, Trash2, X, FileText, Save, Lock } from 'lucide-vue-next';

import CustomInput from '@/Components/Form/CustomInput.vue';
import CustomTable from '@/Components/CustomTable.vue';
import CustomInputFile from '@/Components/Form/CustomInputFile.vue';
import CustomTableAction from '@/Components/CustomTableAction.vue';

const props = defineProps({
    pesananList: Array,
    vendors: {
        type: Array,
        default: () => [],
    },
    stafs: {
        type: Array,
        default: () => [],
    },
    currentUser: Object,
    currentVendorId: String,
    mode: {
        type: String,
        default: 'produksi',
    },
});

const isAdminUser = computed(() => {
    const roleStaf = props.currentUser?.staf?.id_role_staf;
    return String(roleStaf || '').toUpperCase() === 'ROLE-STAF-ADMIN';
});
const isDesainTab = computed(() => props.mode === 'desain');
const isVendorUser = computed(() => props.currentUser?.role === 'vendor');

const headers = computed(() => {
    const baseHeaders = ['ID Pesanan', 'Customer', 'Deadline', 'Status', 'Aksi'];
    return isVendorUser.value
        ? baseHeaders.filter((header) => header !== 'Customer')
        : baseHeaders;
});
const headersProses = ['Kategori', 'Pelaksana', 'Instruksi / Keterangan', 'Qty', 'Status', 'Aksi'];

// State untuk Sub-Tab Kategori
const activeSubTab = ref(isDesainTab.value ? 'DESAIN' : 'SEMUA');

watch(isDesainTab, (val) => {
    activeSubTab.value = val ? 'DESAIN' : 'SEMUA';
});

const subTabs = computed(() => {
    if (isDesainTab.value) {
        return [{ key: 'DESAIN', label: 'DESAIN' }];
    }
    return [
        { key: 'SEMUA', label: 'SEMUA' },
        { key: 'DIGITAL', label: 'DIGITAL' },
        { key: 'OFFSET', label: 'OFFSET' },
        { key: 'INDOOR', label: 'INDOOR' },
        { key: 'OUTDOOR', label: 'OUTDOOR' },
        { key: 'SABLON', label: 'SABLON' },
    ];
});

const isReallocateModalOpen = ref(false);
const reallocatingSchedule = ref(null);
const reallocatingItem = ref(null);

const getDefaultStafId = () => {
    if (props.currentUser?.staf?.id_staf) return props.currentUser.staf.id_staf;
    if (props.currentUser?.id_staf) return props.currentUser.id_staf;
    if (Array.isArray(props.stafs) && props.currentUser) {
        const found = props.stafs.find(s => s.user_id === props.currentUser.id || s.id_user === props.currentUser.id);
        if (found) return found.id_staf;
    }
    return props.stafs?.[0]?.id_staf || null;
};

const reallocateForm = useForm({
    kategori_produksi: '',
    tipe_pengerjaan: 'sendiri',
    id_vendor: null,
    id_staf_pelaksana: null,
    qty_dikerjakan: 1,
    instruksi_pengerjaan: '',
});

const openReallocateModal = (schedule, item) => {
    if (!isAdminUser.value) {
        return alertStore.show('Hanya Admin yang dapat melakukan alokasi ulang.', 'error');
    }
    reallocatingSchedule.value = schedule;
    reallocatingItem.value = item;

    const isVendor = schedule.tipe_pengerjaan === 'vendor';
    reallocateForm.clearErrors();
    reallocateForm.kategori_produksi = schedule.kategori_produksi || (isDesainTab.value ? 'desain' : 'digital');
    reallocateForm.tipe_pengerjaan = isVendor ? 'vendor' : 'sendiri';
    reallocateForm.id_vendor = isVendor ? schedule.id_vendor : (props.vendors?.[0]?.id_vendor || null);
    reallocateForm.id_staf_pelaksana = !isVendor ? (schedule.id_staf_pelaksana || getDefaultStafId()) : null;
    reallocateForm.qty_dikerjakan = Number(schedule.qty_dikerjakan) || Number(item?.jumlah) || 1;
    reallocateForm.instruksi_pengerjaan = schedule.instruksi_pengerjaan || '';

    isReallocateModalOpen.value = true;
};

const closeReallocateModal = () => {
    isReallocateModalOpen.value = false;
    reallocatingSchedule.value = null;
    reallocatingItem.value = null;
    reallocateForm.reset();
    reallocateForm.clearErrors();
};

const submitReallocate = () => {
    if (!reallocatingSchedule.value) return;

    reallocateForm.post(route('produksi.alokasiUlang', reallocatingSchedule.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            closeReallocateModal();
            router.reload({ only: ['pesananProduksi', 'pesananList'], preserveScroll: true });
            alertStore.show('Alokasi ulang berhasil disimpan!', 'success');
        },
        onError: () => {
            alertStore.show('Gagal menyimpan alokasi ulang. Periksa kembali form.', 'error');
        },
    });
};

const isRejectedOrUnallocatedWaiting = (prod) => {
    if (!prod || prod.status_pengerjaan !== 'menunggu') return false;
    return (
        (typeof prod.deskripsi_pengerjaan === 'string' && prod.deskripsi_pengerjaan.startsWith('[DITOLAK VENDOR')) ||
        (prod.tipe_pengerjaan === 'vendor' && !prod.id_vendor)
    );
};

const isRelevantSchedule = (prod) => {
    if (!prod) return false;
    if (!isVendorUser.value && isRejectedOrUnallocatedWaiting(prod)) {
        return false;
    }
    if (isVendorUser.value) {
        return prod.tipe_pengerjaan === 'vendor' && String(prod.id_vendor) === String(props.currentVendorId);
    }
    return true;
};

const isVendorSchedule = (prod) => {
    if (!isVendorUser.value) return true;
    return prod?.tipe_pengerjaan === 'vendor' && String(prod?.id_vendor) === String(props.currentVendorId);
};

// Cek apakah pesanan masih punya jadwal kategori 'desain' yang belum selesai
const isWaitingDesain = (pesanan) => {
    if (!pesanan?.pesanan_item) return false;
    return pesanan.pesanan_item.some(item =>
        item.pesanan_item_produksi?.some(prod => {
            if (isVendorUser.value && !isVendorSchedule(prod)) return false;
            return (
                prod.kategori_produksi?.toLowerCase() === 'desain' &&
                prod.status_pengerjaan !== 'selesai'
            );
        })
    );
};

// Di Tab Produksi, baris yang masih menunggu proses desain di-disable
const isRowDisabled = (pesanan) => {
    return !isDesainTab.value && isWaitingDesain(pesanan);
};

const matchScheduleCategory = (prod, catKey) => {
    if (!isRelevantSchedule(prod) || !prod?.kategori_produksi) return false;
    const cat = prod.kategori_produksi.toUpperCase();
    if (cat === catKey) {
        if (isDesainTab.value && catKey === 'DESAIN') {
            return prod.status_pengerjaan !== 'selesai';
        }
        return true;
    }
    return false;
};

const filteredPesananList = computed(() => {
    if (!props.pesananList) return [];
    if (!isDesainTab.value && activeSubTab.value === 'SEMUA') {
        return props.pesananList;
    }
    const targetKey = isDesainTab.value ? 'DESAIN' : activeSubTab.value;
    return props.pesananList.filter(pesanan => {
        if (!pesanan.pesanan_item) return false;
        return pesanan.pesanan_item.some(item => {
            if (!item.pesanan_item_produksi) return false;
            return item.pesanan_item_produksi.some(prod => matchScheduleCategory(prod, targetKey));
        });
    });
});

const getCategoryCount = (catKey) => {
    if (!props.pesananList) return 0;
    if (!isDesainTab.value && catKey === 'SEMUA') {
        return props.pesananList.length;
    }
    let count = 0;
    props.pesananList.forEach(pesanan => {
        pesanan.pesanan_item?.forEach(item => {
            item.pesanan_item_produksi?.forEach(prod => {
                if (matchScheduleCategory(prod, catKey)) {
                    count++;
                }
            });
        });
    });
    return count;
};

const formatTanggal = (tgl) => {
    if (!tgl) return '-';
    const date = new Date(tgl);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')} ${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
};
const isDeadlinePassed = (dateStr) => new Date(dateStr) < new Date();
const cleanProductName = (name) => name ? name.replace(/^[A-Za-z]+-\d+-/, '').replace(/-/g, ' ') : '';
const parseAtribut = (str) => { if (!str) return null; if (typeof str === 'object') return str; try { return JSON.parse(str); } catch (e) { return null; } };
const getValidAttributes = (str) => { const p = parseAtribut(str); return (!p || typeof p !== 'object') ? [] : Object.entries(p).filter(([_, v]) => v !== null && v !== undefined && v !== '').map(([k, v]) => ({ key: k, value: v })); };

const parseFileDesainRaw = (item) => {
    if (!item?.file_desain) return null;
    if (typeof item.file_desain === 'string') {
        try {
            return JSON.parse(item.file_desain);
        } catch (e) {
            return item.file_desain;
        }
    }
    return item.file_desain;
};

const getFileList = (item) => {
    const fd = parseFileDesainRaw(item);
    if (!fd) return [];
    if (Array.isArray(fd)) {
        return fd.filter(Boolean).map(entry => {
            if (typeof entry === 'string') return entry;
            return entry?.nilai || entry?.path || entry?.url || entry?.name || '';
        }).filter(Boolean);
    }
    if (typeof fd === 'object') {
        if (fd.tipe === 'upload' && fd.nilai) return [fd.nilai];
        const val = fd.path || fd.url || fd.name;
        return val ? [val] : [];
    }
    return [];
};

const getFileDisplay = (item) => {
    const fd = parseFileDesainRaw(item);
    if (fd && typeof fd === 'object' && !Array.isArray(fd) && fd.tipe) {
        return {
            tipe: fd.tipe,
            files: fd.tipe === 'upload' && fd.nilai ? [fd.nilai] : [],
            nilai: fd.nilai || '',
        };
    }
    const files = getFileList(item);
    if (files.length > 0) {
        return { tipe: 'upload', files, nilai: files[0] };
    }
    if (item?.tipe_file) {
        return { tipe: item.tipe_file, files: [], nilai: item.tipe_file === 'link' ? item.link_file : (item.file?.name || 'Kosong') };
    }
    return null;
};

const checkAccess = (schedule) => {
    const role = props.currentUser?.role;
    if (role === 'vendor') return (schedule.tipe_pengerjaan === 'vendor' && schedule.id_vendor === props.currentVendorId) ? 'edit' : 'none';
    return (schedule.status_pengerjaan === 'selesai' && !isAdminUser.value) ? 'view' : 'edit';
};

const canEditItemSpec = () => {
    const role = props.currentUser?.role;
    return role !== 'vendor';
};

// ==========================================
// FILTER ITEM & JADWAL KHUSUS TAB DESAIN
// ==========================================
const getDisplayedSchedules = (item) => {
    const schedules = (item?.pesanan_item_produksi || []).filter(isRelevantSchedule);
    if (!isDesainTab.value) return schedules;
    return schedules.filter(prod => prod.kategori_produksi?.toLowerCase() === 'desain');
};

const getDisplayedSchedulesFromPesanan = (pesanan) => {
    const result = [];
    (pesanan?.pesanan_item || []).forEach(item => {
        getDisplayedSchedules(item).forEach(schedule => {
            result.push({ item, schedule });
        });
    });
    return result;
};

const modalItems = computed(() => {
    const items = selectedPesananDetail.value?.pesanan_item || [];
    return items.filter(item => getDisplayedSchedules(item).length > 0);
});

// ==========================================
// LOGIC MODAL DETAIL & EDIT FILE / CATATAN
// ==========================================
const isDetailModalOpen = ref(false);
const selectedPesananDetail = ref(null);
const editingItemId = ref(null);
const initialExistingFiles = ref([]);
const fileInputRef = ref(null);

const itemEditForm = useForm({
    catatan: '',
    tipe_file_desain: 'upload',
    existing_files: [],
    new_files: [],
    link_file_desain: '',
    keterangan_file_desain: '',
});

const initialSpecSnapshot = ref({
    tipe: 'upload',
    existingFiles: [],
    link: '',
    keterangan: '',
});

const openDetailModal = (pesanan) => {
    if (isRowDisabled(pesanan) && !isAdminUser.value) {
        return alertStore.show('Menunggu proses desain selesai terlebih dahulu.', 'warning');
    }
    selectedPesananDetail.value = pesanan;
    editingItemId.value = null;
    initialExistingFiles.value = [];
    itemEditForm.reset();
    isDetailModalOpen.value = true;
};

const closeDetailModal = () => {
    isDetailModalOpen.value = false;
    selectedPesananDetail.value = null;
    editingItemId.value = null;
    initialExistingFiles.value = [];
    itemEditForm.reset();
};

const startEditItem = (item) => {
    const fd = parseFileDesainRaw(item);
    const currentFiles = [...getFileList(item)];

    let tipe = 'upload';
    let link = '';
    let keterangan = '';

    if (fd && typeof fd === 'object' && !Array.isArray(fd) && ['upload', 'link', 'email', 'wa'].includes(fd.tipe)) {
        tipe = fd.tipe;
        if (fd.tipe === 'link') link = fd.nilai || '';
        else if (['email', 'wa'].includes(fd.tipe)) keterangan = fd.nilai || '';
    }

    editingItemId.value = item.id;
    initialExistingFiles.value = [...currentFiles];
    initialSpecSnapshot.value = {
        tipe,
        existingFiles: [...currentFiles],
        link,
        keterangan,
    };

    itemEditForm.clearErrors();
    itemEditForm.catatan = item.catatan || '';
    itemEditForm.tipe_file_desain = tipe;
    itemEditForm.existing_files = [...currentFiles];
    itemEditForm.new_files = [];
    itemEditForm.link_file_desain = link;
    itemEditForm.keterangan_file_desain = keterangan;
};

const cancelEditItem = () => {
    editingItemId.value = null;
    initialExistingFiles.value = [];
    itemEditForm.reset();
    itemEditForm.clearErrors();
};

const removeExistingFile = (index) => {
    itemEditForm.existing_files.splice(index, 1);
};

const handleMultipleFilesChange = (event) => {
    const files = Array.from(event.target.files || []);
    if (files.length > 0) {
        itemEditForm.new_files = [...itemEditForm.new_files, ...files];
    }
    event.target.value = '';
};

const removeNewFile = (index) => {
    itemEditForm.new_files.splice(index, 1);
};

const saveItemSpec = (item) => {
    const snap = initialSpecSnapshot.value;
    const isFileChanged =
        itemEditForm.tipe_file_desain !== snap.tipe ||
        itemEditForm.new_files.length > 0 ||
        JSON.stringify(itemEditForm.existing_files) !== JSON.stringify(snap.existingFiles) ||
        itemEditForm.link_file_desain !== snap.link ||
        itemEditForm.keterangan_file_desain !== snap.keterangan;

    if (isDesainTab.value && !isFileChanged) {
        alertStore.show('Apakah kamu sudah upload file desain?', 'warning');
    }

    itemEditForm.post(route('produksi.item.update', item.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: (page) => {
            const updatedList = page?.props?.pesananProduksi || page?.props?.pesananList || props.pesananList;
            if (selectedPesananDetail.value && Array.isArray(updatedList)) {
                const freshPesanan = updatedList.find(p => p.id_pesan === selectedPesananDetail.value.id_pesan);
                if (freshPesanan) {
                    selectedPesananDetail.value = freshPesanan;
                }
            }
            editingItemId.value = null;
            initialExistingFiles.value = [];
            itemEditForm.reset();
            alertStore.show('File desain & catatan berhasil diperbarui!', 'success');
        },
        onError: () => {
            alertStore.show('Gagal menyimpan file desain / catatan. Periksa kembali input Anda.', 'error');
        },
    });
};

// ==========================================
// LOGIC MODAL UPDATE PROGRESS
// ==========================================
const isUpdateModalOpen = ref(false);
const selectedSchedule = ref(null);
const selectedItemUpdate = ref(null);
const isViewOnly = ref(false);

const hasPendingDesainInItem = (item) => {
    return (item?.pesanan_item_produksi || []).some(prod =>
        prod.kategori_produksi?.toLowerCase() === 'desain' &&
        prod.status_pengerjaan !== 'selesai'
    );
};

const isScheduleUpdateDisabled = (schedule, item) => {
    if (checkAccess(schedule) !== 'edit') return true;
    const isDesainSchedule = schedule?.kategori_produksi?.toLowerCase() === 'desain';
    if (isDesainSchedule) return false;
    return hasPendingDesainInItem(item) || (selectedPesananDetail.value ? isWaitingDesain(selectedPesananDetail.value) : false);
};

const isScheduleDesain = computed(() => {
    return selectedSchedule.value?.kategori_produksi?.toLowerCase() === 'desain';
});

const updateForm = useForm({
    deskripsi_pengerjaan: '',
    total_tagihan_vendor: null,
    file_nota: null,
    hasil_desain: null,
    tipe_file_desain: 'upload',
    file_desain_upload: null,
    link_file_desain: '',
    keterangan_file_desain: '',
});

const fileNotaObj = ref({ tipe_file: 'upload', file: null, link_file: '' });
const fileHasilObj = ref({ tipe_file: 'upload', file: null, link_file: '' });
const fileDesainUploadObj = ref({ tipe_file: 'upload', file: null, link_file: '' });

const responVendor = (schedule, aksi) => {
    router.post(
        route('produksi.responVendor', schedule.id),
        {
            aksi,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                router.reload({ only: ['pesananProduksi', 'pesananList'], preserveScroll: true });
                alertStore.show(
                    aksi === 'terima'
                        ? 'Tugas diterima dan status menjadi Sedang Diproses.'
                        : 'Tugas ditolak dan dikembalikan ke Tab Alokasi.',
                    aksi === 'terima' ? 'success' : 'warning'
                );
            },
            onError: () => alertStore.show('Gagal memproses respon tugas vendor.', 'error'),
        }
    );
};

const openUpdateModal = (schedule, item) => {
    const access = checkAccess(schedule);
    if (access === 'none') return alertStore.show('Akses Ditolak!', 'error');
    isViewOnly.value = access === 'view';
    selectedSchedule.value = schedule;
    selectedItemUpdate.value = item;

    const existingFd = parseFileDesainRaw(item);
    let initialTipe = 'upload';
    let initialLink = '';
    let initialKet = '';

    if (existingFd && typeof existingFd === 'object' && !Array.isArray(existingFd)) {
        if (['upload', 'link', 'email', 'wa'].includes(existingFd.tipe)) {
            initialTipe = existingFd.tipe;
        }
        if (existingFd.tipe === 'link') {
            initialLink = existingFd.nilai || '';
        } else if (['email', 'wa'].includes(existingFd.tipe)) {
            initialKet = existingFd.nilai || '';
        }
    }

    updateForm.clearErrors();
    updateForm.deskripsi_pengerjaan = schedule.deskripsi_pengerjaan || '';
    updateForm.total_tagihan_vendor = schedule.total_tagihan_vendor || null;
    updateForm.file_nota = null;
    updateForm.hasil_desain = null;
    updateForm.tipe_file_desain = initialTipe;
    updateForm.file_desain_upload = null;
    updateForm.link_file_desain = initialLink;
    updateForm.keterangan_file_desain = initialKet;

    fileNotaObj.value = { tipe_file: 'upload', file: schedule.file_nota || null, link_file: '' };
    fileHasilObj.value = { tipe_file: 'upload', file: schedule.file_revisi || null, link_file: '' };
    fileDesainUploadObj.value = {
        tipe_file: 'upload',
        file: (existingFd && existingFd.tipe === 'upload') ? existingFd.nilai : null,
        link_file: '',
    };
    isUpdateModalOpen.value = true;
};

const closeUpdateModal = () => {
    isUpdateModalOpen.value = false;
    updateForm.reset();
    updateForm.clearErrors();
};

const submitUpdate = () => {
    updateForm.post(route('produksi.selesaikan', selectedSchedule.value.id), {
        forceFormData: true,
        onSuccess: () => {
            closeUpdateModal();
            router.reload({ only: ['pesananProduksi', 'pesananList'], preserveScroll: true });
            alertStore.show('Progress diperbarui!', 'success');
        },
        onError: () => alertStore.show('Gagal memperbarui progress. Periksa file Anda.', 'error')
    });
};
</script>

<template>
    <div class="space-y-6">

        <!-- SUB-TAB KATEGORI -->
        <div class="flex flex-wrap items-center gap-2 pb-2 border-b border-base-200">
            <button
                v-for="tab in subTabs"
                :key="tab.key"
                @click="activeSubTab = tab.key"
                class="flex items-center gap-2 px-4 py-2 text-xs font-bold uppercase transition-all border rounded-xl"
                :class="activeSubTab === tab.key ? 'bg-primary text-primary-content border-primary shadow-sm' : 'bg-base-100 text-base-content/70 border-base-300 hover:bg-base-200'"
            >
                <span>{{ tab.label }}</span>
                <span
                    class="px-1.5 py-0.5 text-[10px] font-black rounded-full"
                    :class="activeSubTab === tab.key ? 'bg-primary-content text-primary' : 'bg-base-200 text-base-content/60'"
                >
                    {{ getCategoryCount(tab.key) }}
                </span>
            </button>
        </div>

        <!-- TABEL LIST PESANAN -->
        <CustomTable :headers="headers" :pagination="false">
            <tr
                v-for="pesanan in filteredPesananList"
                :key="pesanan.id_pesan"
                class="transition-colors"
                :class="isRowDisabled(pesanan) && !isAdminUser ? 'bg-base-200/50 opacity-65 select-none' : 'hover:bg-base-200/50'"
            >
                <!-- 1. ID Pesanan -->
                <td class="px-4 py-4 font-mono text-xs font-bold whitespace-nowrap" :class="isRowDisabled(pesanan) && !isAdminUser ? 'text-base-content/50' : 'text-primary'">
                    {{ pesanan.id_pesan }}
                </td>

                <!-- 2. Customer -->
                <td v-if="!isVendorUser" class="px-4 py-4 whitespace-nowrap">
                    <div class="font-bold text-base-content">{{ pesanan.customer?.user?.name || 'Walk-in / Umum' }}</div>
                    <div class="text-[10px] text-base-content/50">{{ pesanan.customer?.id_customer || '-' }}</div>
                </td>

                <!-- 3. Deadline -->
                <td class="px-4 py-4 whitespace-nowrap">
                    <div class="flex items-center gap-1.5">
                        <Clock class="w-3.5 h-3.5 opacity-50" />
                        <span class="font-black tracking-tight" :class="isDeadlinePassed(pesanan.waktu_deadline) ? 'text-error' : 'text-base-content'">
                            {{ formatTanggal(pesanan.waktu_deadline) }}
                        </span>
                    </div>
                </td>

                <!-- 4. Status -->
                <td class="px-4 py-4 whitespace-nowrap">
                    <span
                        v-if="isRowDisabled(pesanan)"
                        class="inline-flex items-center gap-1.5 text-[10px] sm:text-xs font-bold px-2.5 py-1 rounded-full border border-amber-300 text-amber-700 bg-amber-50 w-fit"
                    >
                        <Lock class="w-3 h-3" /> Menunggu proses desain
                    </span>
                    <span
                        v-else
                        class="flex items-center gap-1.5 text-[10px] sm:text-xs font-bold px-2.5 py-1 rounded-full border border-blue-200 text-blue-600 bg-blue-50 w-fit"
                    >
                        <span class="w-1.5 h-1.5 rounded-full bg-blue-600 animate-pulse"></span> Sedang Diproses
                    </span>
                </td>

                <!-- 5. Aksi Pop-up -->
                <td class="px-4 py-4 text-center whitespace-nowrap">
                    <div v-if="isRowDisabled(pesanan) && !isAdminUser" class="inline-flex items-center gap-1 text-xs font-semibold text-amber-700/80">
                        <span>Menunggu proses desain</span>
                    </div>
                    <CustomTableAction v-else v-slot="{ close }">
                        <div class="px-4 py-2 text-[10px] font-black text-base-content/40 uppercase tracking-widest border-b border-base-300/50 mb-1 text-left">
                            Menu {{ isDesainTab ? 'Desain' : 'Produksi' }}
                        </div>

                        <button @click="openDetailModal(pesanan); close()" class="flex items-center w-full text-left whitespace-nowrap px-4 py-2.5 text-sm font-bold text-base-content hover:bg-base-200 transition-colors">
                            <svg class="w-4 h-4 mr-3 shrink-0 opacity-40" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                            </svg>
                            Detail & Pengerjaan
                        </button>

                        <div class="my-1 border-t border-base-300/50" v-if="currentUser?.role !== 'vendor'"></div>

                        <a v-if="currentUser?.role !== 'vendor'" :href="route('pesan.cetakLabel', pesanan.id_pesan)" target="_blank" @click="close()" class="flex items-center w-full text-left whitespace-nowrap px-4 py-2.5 text-sm font-bold text-info hover:bg-info/10 transition-colors">
                            <Printer class="w-4 h-4 mr-3 shrink-0" /> Cetak Label
                        </a>

                        <a v-if="currentUser?.role !== 'vendor'" :href="route('pesan.cetakNota', pesanan.id_pesan)" target="_blank" @click="close()" class="flex items-center w-full text-left whitespace-nowrap px-4 py-2.5 text-sm font-bold text-warning hover:bg-warning/10 transition-colors">
                            <Printer class="w-4 h-4 mr-3 shrink-0" /> Cetak Nota
                        </a>
                    </CustomTableAction>
                </td>
            </tr>

            <tr v-if="filteredPesananList.length === 0">
                <td colspan="5" class="px-6 py-20 text-center">
                    <div class="flex flex-col items-center justify-center opacity-30">
                        <Inbox class="w-12 h-12 mb-4" />
                        <h3 class="text-base font-semibold text-base-content">Tidak Ada Pekerjaan</h3>
                        <p class="mt-1 text-sm text-base-content/50">Belum ada pesanan untuk kategori {{ activeSubTab }} saat ini.</p>
                    </div>
                </td>
            </tr>
        </CustomTable>

        <!-- MODAL DETAIL PRODUK & PENGERJAAN -->
        <dialog class="modal" :class="{'modal-open': isDetailModalOpen}">
            <div class="max-w-5xl p-0 modal-box rounded-2xl">
                <div class="flex items-center justify-between p-4 border-b sm:p-5 border-base-200 bg-base-50">
                    <div>
                        <h3 class="text-base font-bold text-base-content">Detail Item & Status Pengerjaan</h3>
                        <p class="text-[11px] sm:text-sm font-medium text-base-content/50 mt-0.5">ID Transaksi: <span class="font-bold text-primary">{{ selectedPesananDetail?.id_pesan }}</span></p>
                    </div>
                    <button @click="closeDetailModal" class="btn btn-sm btn-circle btn-ghost text-base-content/40 hover:text-error">✕</button>
                </div>

                <div class="p-4 sm:p-5 max-h-[75vh] overflow-y-auto custom-scrollbar space-y-6">
                    <div v-for="item in modalItems" :key="item.id" class="overflow-hidden border shadow-sm rounded-xl border-base-200 bg-base-100">

                        <!-- Bagian Detail Produk (Atas) -->
                        <div class="flex flex-col gap-4 p-4 border-b bg-base-50/30 border-base-200 sm:flex-row">
                            <div class="sm:w-2/5">
                                <span class="text-[9px] sm:text-[10px] font-black text-base-content/50 uppercase tracking-widest block mb-1.5">Item Produk</span>
                                <h4 class="text-sm font-black capitalize sm:text-base text-base-content">{{ cleanProductName(item.nama_produk_snapshot) }}</h4>

                                <div v-if="getValidAttributes(item.atribut_custom_snapshot).length > 0" class="mt-1 text-[10px] font-bold text-primary flex flex-wrap gap-1 mb-2">
                                    <span v-for="(attr, idx) in getValidAttributes(item.atribut_custom_snapshot)" :key="attr.key">
                                        <span v-if="idx > 0" class="mx-1 opacity-40 text-base-content">|</span>
                                        <span class="opacity-70">{{ attr.key }}:</span> {{ attr.value }}
                                    </span>
                                </div>

                                <div v-if="item.pesanan_item_finishing?.length" class="flex flex-col gap-0.5 mb-2 mt-1">
                                    <div v-for="(fin, fIdx) in item.pesanan_item_finishing" :key="'fin'+fIdx" class="flex items-start gap-1">
                                        <span class="mt-px text-xs opacity-50">▸</span>
                                        <span class="text-xs font-medium text-base-content">{{ fin.nama_finishing_snapshot }}</span>
                                    </div>
                                </div>
                            </div>

                            <div class="sm:flex-1">
                                <div class="flex items-center justify-between gap-2 mb-1.5">
                                    <span class="text-[9px] sm:text-[10px] font-black text-base-content/50 uppercase tracking-widest">Spesifikasi / Catatan</span>
                                    <button
                                        v-if="canEditItemSpec() && editingItemId !== item.id"
                                        type="button"
                                        @click="startEditItem(item)"
                                        class="inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-bold text-primary bg-primary/10 hover:bg-primary/20 rounded-md transition-colors"
                                    >
                                        <Pencil class="w-3 h-3" /> Edit File & Catatan
                                    </button>
                                </div>

                                <template v-if="editingItemId !== item.id">
                                    <div v-if="getFileDisplay(item)" class="mb-2 flex flex-wrap gap-1.5">
                                        <template v-if="getFileDisplay(item).tipe === 'upload'">
                                            <template v-if="getFileDisplay(item).files.length > 0">
                                                <a
                                                    v-for="(filePath, fIdx) in getFileDisplay(item).files"
                                                    :key="fIdx"
                                                    :href="'/storage/' + filePath"
                                                    target="_blank"
                                                    class="inline-flex items-center gap-1 text-[10px] font-bold text-blue-600 hover:underline bg-blue-50 px-2 py-0.5 rounded border border-blue-100 max-w-52 truncate"
                                                    :title="filePath"
                                                >
                                                    📁 {{ filePath.split('/').pop() }}
                                                </a>
                                            </template>
                                            <span v-else class="inline-flex items-center gap-1 text-[10px] font-bold text-blue-600 bg-blue-50 px-2 py-0.5 rounded border border-blue-100 max-w-40 truncate">
                                                📁 {{ getFileDisplay(item).nilai }}
                                            </span>
                                        </template>
                                        <template v-else-if="getFileDisplay(item).tipe === 'link'">
                                            <a :href="getFileDisplay(item).nilai.startsWith('http') ? getFileDisplay(item).nilai : 'https://' + getFileDisplay(item).nilai" target="_blank" class="inline-flex items-center gap-1 text-[10px] font-bold text-purple-600 hover:underline bg-purple-50 px-2 py-0.5 rounded border border-purple-100">🔗 GDrive Link</a>
                                        </template>
                                        <template v-else-if="getFileDisplay(item).tipe === 'email'">
                                            <span class="inline-flex items-center gap-1 text-[10px] font-bold text-amber-700 bg-amber-50 px-2 py-0.5 rounded border border-amber-200">
                                                ✉️ Email: {{ getFileDisplay(item).nilai || 'Via Email' }}
                                            </span>
                                        </template>
                                        <template v-else-if="getFileDisplay(item).tipe === 'wa'">
                                            <span class="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded border border-emerald-200">
                                                💬 WA: {{ getFileDisplay(item).nilai || 'Via WhatsApp' }}
                                            </span>
                                        </template>
                                    </div>
                                    <div v-else class="mb-2 inline-flex items-center gap-1 text-[10px] font-bold text-red-600 bg-red-50 px-2 py-0.5 rounded border border-red-100">❌ File Belum Ada</div>
                                    <p class="text-[11px] italic opacity-80 leading-tight border-l-2 border-base-300 pl-2 mt-1">"{{ item.catatan ?? "Tidak ada Catatan" }}"</p>
                                </template>

                                <form v-else @submit.prevent="saveItemSpec(item)" class="p-3 mt-1 space-y-3 border rounded-xl bg-base-200/50 border-base-300">
                                    <div>
                                        <label class="block text-[10px] font-black uppercase tracking-wider text-base-content/70 mb-1.5">
                                            Metode File Desain (4 Cara)
                                        </label>
                                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-1.5 mb-2.5">
                                            <button type="button" @click="itemEditForm.tipe_file_desain = 'upload'" class="px-2 py-1 text-[10px] font-bold rounded-lg border transition-colors" :class="itemEditForm.tipe_file_desain === 'upload' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Upload File</button>
                                            <button type="button" @click="itemEditForm.tipe_file_desain = 'link'" class="px-2 py-1 text-[10px] font-bold rounded-lg border transition-colors" :class="itemEditForm.tipe_file_desain === 'link' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Link</button>
                                            <button type="button" @click="itemEditForm.tipe_file_desain = 'email'" class="px-2 py-1 text-[10px] font-bold rounded-lg border transition-colors" :class="itemEditForm.tipe_file_desain === 'email' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Email</button>
                                            <button type="button" @click="itemEditForm.tipe_file_desain = 'wa'" class="px-2 py-1 text-[10px] font-bold rounded-lg border transition-colors" :class="itemEditForm.tipe_file_desain === 'wa' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Via WA</button>
                                        </div>

                                        <div v-if="itemEditForm.tipe_file_desain === 'upload'">
                                            <label class="block text-[10px] font-black uppercase tracking-wider text-base-content/70 mb-1">File Desain Tersimpan</label>
                                            <div v-if="itemEditForm.existing_files.length > 0" class="flex flex-wrap gap-1.5 mb-2">
                                                <div v-for="(exFile, idx) in itemEditForm.existing_files" :key="idx" class="inline-flex items-center gap-1.5 px-2 py-1 text-[10px] font-semibold bg-base-100 border border-base-300 rounded-lg max-w-full">
                                                    <FileText class="w-3 h-3 text-blue-600 shrink-0" />
                                                    <span class="truncate max-w-40" :title="exFile">{{ exFile.split('/').pop() }}</span>
                                                    <button type="button" @click="removeExistingFile(idx)" class="text-error hover:bg-error/10 rounded p-0.5" title="Hapus file ini"><X class="w-3 h-3" /></button>
                                                </div>
                                            </div>
                                            <p v-else class="text-[10px] italic text-base-content/50 mb-2">Tidak ada file tersimpan.</p>

                                            <label class="block text-[10px] font-black uppercase tracking-wider text-base-content/70 mb-1">Tambah File Baru (Bisa Banyak & Semua Format)</label>
                                            <input ref="fileInputRef" type="file" multiple @change="handleMultipleFilesChange" class="w-full text-xs file-input file-input-bordered file-input-xs" />

                                            <div v-if="itemEditForm.new_files.length > 0" class="flex flex-wrap gap-1.5 mt-2">
                                                <div v-for="(nf, nIdx) in itemEditForm.new_files" :key="nIdx" class="inline-flex items-center gap-1.5 px-2 py-1 text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-lg">
                                                    <span class="truncate max-w-40" :title="nf.name">+ {{ nf.name }}</span>
                                                    <button type="button" @click="removeNewFile(nIdx)" class="text-error hover:bg-error/10 rounded p-0.5" title="Batalkan file ini"><Trash2 class="w-3 h-3" /></button>
                                                </div>
                                            </div>
                                            <p v-if="itemEditForm.errors?.new_files || itemEditForm.errors?.['new_files.0']" class="mt-1 text-[10px] font-semibold text-error">{{ itemEditForm.errors.new_files || itemEditForm.errors['new_files.0'] }}</p>
                                        </div>

                                        <div v-else-if="itemEditForm.tipe_file_desain === 'link'">
                                            <label class="block text-[10px] font-black uppercase tracking-wider text-base-content/70 mb-1">Link File Desain (GDrive / Cloud)</label>
                                            <input type="text" v-model="itemEditForm.link_file_desain" placeholder="https://drive.google.com/..." class="w-full text-xs rounded-lg input input-bordered input-xs bg-base-100" />
                                            <p v-if="itemEditForm.errors?.link_file_desain" class="mt-1 text-[10px] font-semibold text-error">{{ itemEditForm.errors.link_file_desain }}</p>
                                        </div>

                                        <div v-else-if="itemEditForm.tipe_file_desain === 'email'">
                                            <label class="block text-[10px] font-black uppercase tracking-wider text-base-content/70 mb-1">Keterangan File Via Email</label>
                                            <input type="text" v-model="itemEditForm.keterangan_file_desain" placeholder="Dikirim / diterima melalui Email" class="w-full text-xs rounded-lg input input-bordered input-xs bg-base-100" />
                                        </div>

                                        <div v-else-if="itemEditForm.tipe_file_desain === 'wa'">
                                            <label class="block text-[10px] font-black uppercase tracking-wider text-base-content/70 mb-1">Keterangan File Via WhatsApp</label>
                                            <input type="text" v-model="itemEditForm.keterangan_file_desain" placeholder="Dikirim / diterima melalui WhatsApp" class="w-full text-xs rounded-lg input input-bordered input-xs bg-base-100" />
                                        </div>
                                    </div>

                                    <div>
                                        <label class="block text-[10px] font-black uppercase tracking-wider text-base-content/70 mb-1">Catatan Produksi / Item</label>
                                        <textarea v-model="itemEditForm.catatan" rows="2" class="w-full text-xs textarea textarea-bordered rounded-xl bg-base-100" placeholder="Tulis catatan untuk item ini..."></textarea>
                                        <p v-if="itemEditForm.errors?.catatan" class="mt-1 text-[10px] font-semibold text-error">{{ itemEditForm.errors.catatan }}</p>
                                    </div>

                                    <div class="flex items-center justify-end gap-2 pt-1">
                                        <button type="button" @click="cancelEditItem" :disabled="itemEditForm.processing" class="btn btn-xs btn-ghost">Batal</button>
                                        <button type="submit" :disabled="itemEditForm.processing" class="gap-1 btn btn-xs btn-primary">
                                            <Save class="w-3 h-3" />
                                            {{ itemEditForm.processing ? 'Menyimpan...' : 'Simpan' }}
                                        </button>
                                    </div>
                                </form>
                            </div>

                            <div class="sm:w-24 sm:text-right">
                                <span class="text-[9px] sm:text-[10px] font-black text-base-content/50 uppercase tracking-widest block mb-1.5">Qty</span>
                                <span class="text-lg font-black text-base-content">{{ item.jumlah }}</span>
                            </div>
                        </div>

                        <!-- Bagian Progress Pekerjaan (Bawah) -->
                        <div class="p-0 overflow-x-auto sm:p-2 [&::-webkit-scrollbar]:h-1.5 [&::-webkit-scrollbar-thumb]:bg-base-300 [&::-webkit-scrollbar-thumb]:rounded-full pb-2">
                            <div class="min-w-180">
                                <CustomTable :headers="headersProses" class="bg-transparent border-none shadow-none">
                                    <tr v-for="schedule in getDisplayedSchedules(item)" :key="schedule.id" class="border-b border-base-200/50 hover:bg-base-200/30">
                                        <td class="px-4 py-3 text-xs whitespace-nowrap">
                                            <span class="px-2 py-0.5 font-bold uppercase text-[10px] bg-base-200 rounded-md border border-base-300">
                                                {{ schedule.kategori_produksi || '-' }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-3 text-xs font-medium whitespace-nowrap">
                                            {{ schedule.tipe_pengerjaan === 'sendiri' ? 'In-House' : (schedule.vendor?.nama_vendor || 'Vendor') }}
                                            <div v-if="schedule.file_revisi" class="mt-1">
                                                <a :href="'/storage/' + schedule.file_revisi" target="_blank" class="inline-flex items-center gap-1 text-[10px] font-bold text-emerald-600 hover:underline bg-emerald-50 px-1.5 py-0.5 rounded border border-emerald-100">
                                                    ✅ Hasil File
                                                </a>
                                            </div>
                                        </td>
                                        <td class="px-4 py-3 text-xs text-base-content/70 whitespace-nowrap">{{ schedule.instruksi_pengerjaan || '-' }}</td>
                                        <td class="px-4 py-3 text-xs font-semibold text-center whitespace-nowrap">{{ schedule.qty_dikerjakan }}</td>
                                        <td class="px-4 py-3 text-center whitespace-nowrap">
                                            <button v-if="schedule.status_pengerjaan === 'selesai'" @click="openUpdateModal(schedule, item)" class="inline-flex gap-1.5 text-xs font-medium text-green-600 hover:underline">
                                                <CheckCircle class="w-3.5 h-3.5" /> Selesai
                                            </button>
                                            <span v-else class="inline-flex gap-1.5 text-xs font-medium text-base-content/50"><span class="w-1.5 h-1.5 rounded-full bg-base-content/30"></span> Proses</span>
                                        </td>
                                        <td class="px-4 py-3 text-center whitespace-nowrap">
                                            <div class="inline-flex items-center justify-center gap-2">
                                                <template v-if="schedule.status_pengerjaan === 'menunggu' && currentUser?.role === 'vendor' && checkAccess(schedule) === 'edit'">
                                                    <button type="button" @click="responVendor(schedule, 'terima')" class="px-2 py-0.5 text-[11px] font-bold text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-md hover:bg-emerald-100">Terima</button>
                                                    <button type="button" @click="responVendor(schedule, 'tolak')" class="px-2 py-0.5 text-[11px] font-bold text-error bg-error/10 border border-error/20 rounded-md hover:bg-error/20">Tolak</button>
                                                </template>
                                                <template v-else-if="schedule.status_pengerjaan !== 'selesai'">
                                                    <button
                                                        type="button"
                                                        @click="!isScheduleUpdateDisabled(schedule, item) && openUpdateModal(schedule, item)"
                                                        class="text-xs font-medium transition-colors"
                                                        :class="isScheduleUpdateDisabled(schedule, item)
                                                            ? 'text-base-content/30 cursor-not-allowed'
                                                            : 'text-blue-600 hover:underline'"
                                                        :disabled="isScheduleUpdateDisabled(schedule, item)"
                                                        :title="isScheduleUpdateDisabled(schedule, item) && schedule?.kategori_produksi?.toLowerCase() !== 'desain' ? 'Menunggu proses desain selesai' : ''"
                                                    >
                                                        Update
                                                    </button>
                                                </template>

                                                <button
                                                    v-if="isAdminUser"
                                                    type="button"
                                                    @click="openReallocateModal(schedule, item)"
                                                    class="px-2 py-0.5 text-[11px] font-bold text-amber-700 bg-amber-50 border border-amber-200 rounded-md hover:bg-amber-100 transition-colors"
                                                >
                                                    Alokasi Ulang
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                </CustomTable>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <form method="dialog" class="modal-backdrop bg-base-content/20"><button @click="closeDetailModal">close</button></form>
        </dialog>

        <!-- MODAL UPDATE PROGRESS -->
        <dialog class="modal" :class="{'modal-open': isUpdateModalOpen}">
            <div class="max-w-lg p-0 modal-box rounded-2xl z-100">
                <div class="flex items-start justify-between p-4 border-b sm:items-center sm:p-5 border-base-200">
                    <div>
                        <h3 class="text-base font-bold text-base-content">
                            {{ isViewOnly ? 'Rincian Laporan Pengerjaan' : (selectedSchedule?.status_pengerjaan === 'selesai' ? 'Edit Laporan Pengerjaan' : 'Perbarui Status Pengerjaan') }}
                        </h3>
                        <p class="text-[11px] sm:text-sm font-medium text-base-content/50 mt-0.5">
                            {{ isViewOnly ? 'Berikut adalah hasil laporan untuk item ini.' : 'Tandai tugas ini sebagai selesai dan isi laporan pengerjaan.' }}
                        </p>
                    </div>
                    <button type="button" @click="closeUpdateModal" class="btn btn-sm btn-circle btn-ghost text-base-content/40 hover:text-error">✕</button>
                </div>

                <form @submit.prevent="submitUpdate">
                    <div class="p-4 sm:p-5 max-h-[70vh] overflow-y-auto space-y-5 custom-scrollbar">
                        <div>
                            <label class="block mb-1.5 text-[11px] font-black uppercase tracking-widest text-base-content/50">Laporan Pengerjaan <span v-if="!isViewOnly" class="text-error">*</span></label>
                            <textarea v-model="updateForm.deskripsi_pengerjaan" :disabled="isViewOnly" class="w-full h-24 font-medium rounded-xl textarea textarea-bordered disabled:bg-base-200 disabled:text-base-content/70 disabled:cursor-not-allowed" placeholder="Tulis rincian hasil pengerjaan..."></textarea>
                        </div>

                        <div v-if="isScheduleDesain" class="p-4 space-y-3 border bg-base-50/70 rounded-xl border-base-200">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-black tracking-widest uppercase text-base-content/70">File Desain Item (4 Metode)</span>
                                <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded bg-primary/10 text-primary">Desain</span>
                            </div>

                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-1.5">
                                <button type="button" :disabled="isViewOnly" @click="updateForm.tipe_file_desain = 'upload'" class="px-2.5 py-1.5 text-[11px] font-bold rounded-lg border transition-colors" :class="updateForm.tipe_file_desain === 'upload' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Upload File</button>
                                <button type="button" :disabled="isViewOnly" @click="updateForm.tipe_file_desain = 'link'" class="px-2.5 py-1.5 text-[11px] font-bold rounded-lg border transition-colors" :class="updateForm.tipe_file_desain === 'link' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Link</button>
                                <button type="button" :disabled="isViewOnly" @click="updateForm.tipe_file_desain = 'email'" class="px-2.5 py-1.5 text-[11px] font-bold rounded-lg border transition-colors" :class="updateForm.tipe_file_desain === 'email' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Email</button>
                                <button type="button" :disabled="isViewOnly" @click="updateForm.tipe_file_desain = 'wa'" class="px-2.5 py-1.5 text-[11px] font-bold rounded-lg border transition-colors" :class="updateForm.tipe_file_desain === 'wa' ? 'bg-primary text-primary-content border-primary' : 'bg-base-100 text-base-content/70 border-base-300'">Via WA</button>
                            </div>

                            <div v-if="updateForm.tipe_file_desain === 'upload'">
                                <input type="file" :disabled="isViewOnly" @change="(e) => { updateForm.file_desain_upload = e.target.files?.[0] || null; }" class="w-full text-xs file-input file-input-bordered file-input-sm" />
                                <p v-if="fileDesainUploadObj.file && !updateForm.file_desain_upload" class="mt-1 text-[10px] text-base-content/60 truncate">File tersimpan saat ini: <span class="font-semibold">{{ String(fileDesainUploadObj.file).split('/').pop() }}</span></p>
                                <p v-if="updateForm.errors?.file_desain_upload" class="mt-1 text-[10px] font-semibold text-error">{{ updateForm.errors.file_desain_upload }}</p>
                            </div>

                            <div v-else-if="updateForm.tipe_file_desain === 'link'">
                                <input type="text" v-model="updateForm.link_file_desain" :disabled="isViewOnly" placeholder="https://drive.google.com/..." class="w-full text-xs input input-bordered input-sm rounded-xl" />
                                <p v-if="updateForm.errors?.link_file_desain" class="mt-1 text-[10px] font-semibold text-error">{{ updateForm.errors.link_file_desain }}</p>
                            </div>

                            <div v-else-if="updateForm.tipe_file_desain === 'email'">
                                <input type="text" v-model="updateForm.keterangan_file_desain" :disabled="isViewOnly" placeholder="Dikirim / diterima melalui Email (opsional)" class="w-full text-xs input input-bordered input-sm rounded-xl" />
                            </div>

                            <div v-else-if="updateForm.tipe_file_desain === 'wa'">
                                <input type="text" v-model="updateForm.keterangan_file_desain" :disabled="isViewOnly" placeholder="Dikirim / diterima melalui WhatsApp (opsional)" class="w-full text-xs input input-bordered input-sm rounded-xl" />
                            </div>
                        </div>

                        <div v-if="selectedSchedule?.tipe_pengerjaan === 'sendiri' && selectedItemUpdate?.id_sku?.startsWith('PRD-0002')" class="p-4 space-y-4 border bg-base-50/50 rounded-xl border-base-200">
                            <div class="flex items-center gap-2 text-xs font-black tracking-widest uppercase text-base-content/70">
                                <UploadCloud class="w-4 h-4 text-base-content/50" /> File Hasil Produksi / Desain
                            </div>
                            <div>
                                <div v-if="isViewOnly">
                                    <a v-if="selectedSchedule?.file_revisi" :href="'/storage/' + selectedSchedule.file_revisi" target="_blank" class="flex justify-center w-full gap-2 font-bold tracking-wide uppercase btn btn-sm btn-outline border-emerald-200 text-emerald-700 hover:bg-emerald-50 hover:border-emerald-300 rounded-xl">
                                        <span>✅</span> Download File Hasil Desain
                                    </a>
                                    <p v-else class="py-2 text-xs italic text-center text-base-content/50">Tidak ada file hasil yang dilampirkan.</p>
                                </div>
                                <CustomInputFile v-else v-model="fileHasilObj" @update:modelValue="updateForm.hasil_desain = $event.file" :error="updateForm.errors?.hasil_desain" :disabled="isViewOnly" label="Upload File Siap Cetak / Mockup (Opsional)" :show-tipe-file="false" />
                            </div>
                        </div>

                        <div v-if="selectedSchedule?.tipe_pengerjaan === 'vendor'" class="p-4 space-y-4 border bg-base-50/50 rounded-xl border-base-200">
                            <div class="flex items-center gap-2 text-xs font-black tracking-widest uppercase text-base-content/70">
                                <Paperclip class="w-4 h-4 text-base-content/50" /> Detail Penagihan Vendor
                            </div>
                            <CustomInput v-model="updateForm.total_tagihan_vendor" type="number" label="Nominal Tagihan (Rp)" placeholder="0" :disabled="isViewOnly" />
                            <div>
                                <div v-if="isViewOnly">
                                    <a v-if="selectedSchedule?.file_nota" :href="'/storage/' + selectedSchedule.file_nota" target="_blank" class="flex justify-center w-full gap-2 mt-1 font-bold tracking-wide text-blue-700 uppercase border-blue-200 btn btn-sm btn-outline hover:bg-blue-50 hover:border-blue-300 rounded-xl">
                                        <span>📁</span> Download Nota Vendor
                                    </a>
                                    <p v-else class="py-2 mt-1 text-xs italic text-center text-base-content/50">Tidak ada nota yang dilampirkan.</p>
                                </div>
                                <CustomInputFile v-else v-model="fileNotaObj" @update:modelValue="updateForm.file_nota = $event.file" :error="updateForm.errors?.file_nota" :disabled="isViewOnly" label="File Nota Tagihan" :show-tipe-file="false" />
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-col-reverse gap-3 p-4 border-t sm:p-5 sm:flex-row sm:justify-end border-base-200 bg-base-50/50 rounded-b-2xl">
                        <button type="button" @click="closeUpdateModal" class="w-full font-bold tracking-wider uppercase sm:w-auto btn btn-sm btn-ghost rounded-xl text-[10px] sm:text-xs">
                            {{ isViewOnly ? 'Tutup' : 'Batal' }}
                        </button>
                        <button v-if="!isViewOnly" type="submit" :disabled="updateForm.processing" class="w-full px-8 font-bold tracking-wider uppercase sm:w-auto btn btn-sm btn-neutral rounded-xl text-[10px] sm:text-xs">
                            {{ selectedSchedule?.status_pengerjaan === 'selesai' ? 'Simpan Perubahan' : 'Tandai Selesai' }}
                        </button>
                    </div>
                </form>
            </div>
            <form method="dialog" class="modal-backdrop bg-base-content/50 z-90"><button @click="closeUpdateModal">close</button></form>
        </dialog>

        <!-- Modal Alokasi Ulang Khusus Admin -->
        <dialog class="modal" :class="{ 'modal-open': isReallocateModalOpen }">
            <div class="max-w-xl p-0 modal-box rounded-2xl">
                <div class="flex items-center justify-between p-4 border-b sm:p-5 border-base-200 bg-base-50">
                    <div>
                        <h3 class="text-base font-bold text-base-content">Alokasi Ulang Pengerjaan</h3>
                        <p class="text-[11px] sm:text-xs font-medium text-base-content/60 mt-0.5">
                            Item: <span class="font-bold text-primary">{{ cleanProductName(reallocatingItem?.nama_produk_snapshot) }}</span>
                        </p>
                    </div>
                    <button type="button" @click="closeReallocateModal" class="btn btn-sm btn-circle btn-ghost text-base-content/40 hover:text-error">✕</button>
                </div>

                <form @submit.prevent="submitReallocate" class="p-4 space-y-4 sm:p-5">
                    <div>
                        <label class="block mb-1 text-[11px] font-black uppercase tracking-widest text-base-content/60">Kategori</label>
                        <select v-model="reallocateForm.kategori_produksi" required class="w-full font-bold select select-sm select-bordered rounded-xl">
                            <option value="digital">Digital</option>
                            <option value="offset">Offset</option>
                            <option value="indoor">Indoor</option>
                            <option value="outdoor">Outdoor</option>
                            <option value="sablon">Sablon</option>
                            <option value="desain">Desain</option>
                        </select>
                    </div>

                    <div>
                        <label class="block mb-1 text-[11px] font-black uppercase tracking-widest text-base-content/60">Tipe Pelaksana</label>
                        <select
                            v-model="reallocateForm.tipe_pengerjaan"
                            @change="
                                if (reallocateForm.tipe_pengerjaan === 'vendor') {
                                    reallocateForm.id_staf_pelaksana = null;
                                    reallocateForm.id_vendor = reallocateForm.id_vendor || (vendors?.[0]?.id_vendor ?? null);
                                } else {
                                    reallocateForm.id_vendor = null;
                                    reallocateForm.id_staf_pelaksana = reallocateForm.id_staf_pelaksana || getDefaultStafId();
                                }
                            "
                            class="w-full font-bold select select-sm select-bordered rounded-xl"
                        >
                            <option value="sendiri">In-House</option>
                            <option value="vendor">Vendor</option>
                        </select>
                    </div>

                    <div v-if="reallocateForm.tipe_pengerjaan === 'vendor'">
                        <label class="block mb-1 text-[11px] font-black uppercase tracking-widest text-base-content/60">Pilih Vendor</label>
                        <select v-model="reallocateForm.id_vendor" required class="w-full font-bold select select-sm select-bordered rounded-xl">
                            <option :value="null" disabled>Pilih Vendor...</option>
                            <option v-for="v in vendors" :key="v.id_vendor" :value="v.id_vendor">{{ v.nama_vendor }}</option>
                        </select>
                    </div>

                    <div v-else>
                        <label class="block mb-1 text-[11px] font-black uppercase tracking-widest text-base-content/60">Pilih Staf In-House</label>
                        <select v-model="reallocateForm.id_staf_pelaksana" required class="w-full font-bold select select-sm select-bordered rounded-xl">
                            <option :value="null" disabled>Pilih Staf...</option>
                            <option v-for="s in stafs" :key="s.id_staf" :value="s.id_staf">
                                {{ s.user?.name || s.nama || s.id_staf }}
                            </option>
                        </select>
                    </div>

                    <div>
                        <label class="block mb-1 text-[11px] font-black uppercase tracking-widest text-base-content/60">Qty Dikerjakan</label>
                        <input
                            type="number"
                            v-model="reallocateForm.qty_dikerjakan"
                            min="1"
                            required
                            class="w-full font-bold input input-sm input-bordered rounded-xl"
                        />
                    </div>

                    <div>
                        <label class="block mb-1 text-[11px] font-black uppercase tracking-widest text-base-content/60">Instruksi Pengerjaan</label>
                        <textarea
                            v-model="reallocateForm.instruksi_pengerjaan"
                            rows="2"
                            placeholder="Opsional (catatan atau instruksi alokasi ulang)..."
                            class="w-full text-xs textarea textarea-bordered rounded-xl"
                        ></textarea>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-base-200">
                        <button type="button" @click="closeReallocateModal" class="btn btn-sm btn-ghost rounded-xl">Batal</button>
                        <button type="submit" :disabled="reallocateForm.processing" class="btn btn-sm btn-primary rounded-xl">
                            {{ reallocateForm.processing ? 'Menyimpan...' : 'Simpan Alokasi Ulang' }}
                        </button>
                    </div>
                </form>
            </div>
            <form method="dialog" class="modal-backdrop bg-base-content/20"><button type="button" @click="closeReallocateModal">close</button></form>
        </dialog>

    </div>
</template>
