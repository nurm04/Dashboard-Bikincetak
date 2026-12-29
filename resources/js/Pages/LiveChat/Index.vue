<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRightLeft,
    Ban,
    Camera,
    Check,
    CheckCheck,
    CornerUpLeft,
    FileText,
    History,
    LogOut,
    MapPin,
    MessageSquare,
    PackagePlus,
    Paperclip,
    Pencil,
    Search,
    Send,
    Star,
    Trash2,
    UploadCloud,
    UserCheck,
    X,
} from 'lucide-vue-next';
import { alertStore } from '@/Utils/alertStore';
import StafLayout from '@/Layouts/StafLayout.vue';
import CustomButton from '@/Components/Form/CustomButton.vue';
import CustomInput from '@/Components/Form/CustomInput.vue';
import CustomSelect from '@/Components/Form/CustomSelect.vue';
import CustomAlertConfirm from '@/Components/CustomAlertConfirm.vue';
import CustomTableAction from '@/Components/CustomTableAction.vue';
import RekomendasiProdukModal from './Partials/RekomendasiProdukModal.vue';

const EDIT_DELETE_WINDOW_MS = 10 * 60 * 1000;

const props = defineProps({
    rooms: {
        type: [Object, Array],
        default: () => [],
    },
    activeRoom: {
        type: Object,
        default: null,
    },
    messages: {
        type: Array,
        default: () => [],
    },
    isAdmin: {
        type: Boolean,
        default: false,
    },
    bisaDilepas: {
        type: Boolean,
        default: false,
    },
    isStafAssigned: {
        type: Boolean,
        default: false,
    },
    stafList: {
        type: Array,
        default: () => [],
    },
});

const page = usePage();
const currentUserId = computed(() => page.props?.auth?.user?.id ?? null);

const localRooms = ref([]);
const localMessages = ref([]);
const roomSearch = ref('');
const onlyStarred = ref(false);

const syncLocalFromProps = () => {
    const rawRooms = Array.isArray(props.rooms) ? props.rooms : (props.rooms?.data ?? []);
    localRooms.value = rawRooms.map((r) => ({ ...r }));
    localMessages.value = Array.isArray(props.messages) ? props.messages.map((m) => ({ ...m })) : [];
};

watch(
    () => [props.rooms, props.messages, props.activeRoom?.id_room],
    () => {
        syncLocalFromProps();
    },
    { immediate: true, deep: true }
);

watch(
    () => props.activeRoom?.id_room,
    () => {
        onlyStarred.value = false;
    }
);

const isMessageStarred = (msg) => Array.isArray(msg?.bintang) && msg.bintang.length > 0;

const displayedMessages = computed(() => {
    if (!onlyStarred.value) return localMessages.value;
    return localMessages.value.filter(isMessageStarred);
});

const toggleOnlyStarred = () => {
    onlyStarred.value = !onlyStarred.value;
};

const roomList = computed(() => {
    const q = roomSearch.value.trim().toLowerCase();
    if (!q) return localRooms.value;
    return localRooms.value.filter((r) => {
        const nama = (r.customer?.user?.name || r.customer?.nama || r.id_customer || '').toLowerCase();
        const hp = (r.customer?.no_hp || r.customer?.user?.no_hp || '').toLowerCase();
        const kode = String(r.id_room || '').toLowerCase();
        return nama.includes(q) || hp.includes(q) || kode.includes(q);
    });
});

const activeCustomerName = computed(() => {
    const r = props.activeRoom;
    if (!r) return '';
    return r.customer?.user?.name || r.customer?.nama || r.id_customer || 'Customer';
});

const activeCustomerPhone = computed(() => {
    const r = props.activeRoom;
    if (!r) return '-';
    return r.customer?.no_hp || r.customer?.user?.no_hp || '-';
});

const messagesContainer = ref(null);
const fileInputRef = ref(null);
const cameraInputRef = ref(null);
const locationProcessing = ref(false);

const nowTick = ref(Date.now());
let clockTimer = null;
const markedReadIds = new Set();

const isMessageDeleted = (msg) => {
    if (!msg) return false;
    return Boolean(msg.deleted_at || msg.dihapus_pada || msg.is_deleted);
};

const getDeletedLabel = (msg) => {
    if (!msg) return 'Pesan ini dihapus';
    if (msg.tipe_pengirim === 'staf') {
        if (currentUserId.value && msg.id_pengirim_user && msg.id_pengirim_user === currentUserId.value) {
            return 'Anda menghapus pesan ini';
        }
        return 'Pesan ini dihapus';
    }
    return 'Pesan ini dihapus';
};

const isWithin10Minutes = (createdAt) => {
    if (!createdAt) return false;
    const ts = new Date(createdAt).getTime();
    if (Number.isNaN(ts)) return false;
    return nowTick.value - ts <= EDIT_DELETE_WINDOW_MS;
};

const canModifyMessage = (msg) => {
    if (!msg || isMessageDeleted(msg)) return false;
    if (msg.tipe_pengirim !== 'staf') return false;
    return isWithin10Minutes(msg.created_at);
};

const replyTo = ref(null);
const editingMessage = ref(null);
const editText = ref('');
const editProcessing = ref(false);
const deletingMessage = ref(null);
const deleteProcessing = ref(false);

const isDraggingFiles = ref(false);
let dragCounter = 0;

const showRekomendasiModal = ref(false);
const showAlihModal = ref(false);
const showLepasConfirm = ref(false);

const messageForm = useForm({
    jenis_pesan: 'text',
    isi_pesan: '',
    balas_ke_id_pesan_chat: null,
    sumber_ambil: 'upload',
    files: [],
});

const alihForm = useForm({
    id_staf_tujuan: '',
    alasan: '',
});

const formatJam = (iso) => {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
};

const formatRp = (angka) =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(angka) || 0);

const parseJsonList = (val) => {
    if (Array.isArray(val)) return val;
    if (typeof val === 'string' && val.trim() !== '') {
        try {
            const parsed = JSON.parse(val);
            return Array.isArray(parsed) ? parsed : [];
        } catch {
            return [];
        }
    }
    return [];
};

const parseJsonObject = (val) => {
    if (val && typeof val === 'object' && !Array.isArray(val)) return val;
    if (typeof val === 'string' && val.trim() !== '') {
        try {
            const parsed = JSON.parse(val);
            return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
        } catch {
            return {};
        }
    }
    return {};
};

const getRekomendasiItemSubtotal = (item) => {
    const qty = Number(item?.jumlah) || 1;
    let hargaSatuan = Number(item?.harga_satuan_snapshot) || 0;
    const attr = parseJsonObject(item?.atribut_custom_snapshot);

    if (attr['Jumlah Halaman'] !== undefined) {
        const hal = Math.max(1, parseInt(attr['Jumlah Halaman'], 10) || 1);
        const nama = String(item?.nama_produk_snapshot || '').toLowerCase();
        const sisi = nama.includes('2 sisi') || nama.includes('dua sisi') || nama.includes('bolak') ? 2 : 1;
        hargaSatuan += Math.max(0, hal - 1) * sisi * 1500;
    }

    if (attr['Luas Dihargai (m2)'] !== undefined) {
        const luas = Math.max(1, parseFloat(attr['Luas Dihargai (m2)']) || 1);
        hargaSatuan *= luas;
    }

    const finishings = parseJsonList(item?.finishing);
    let totalFinishing = 0;
    finishings.forEach((f) => {
        const val = Number(f?.harga_finishing_snapshot) || 0;
        const biaya = f?.tipe === 'persen' ? hargaSatuan * (val / 100) : val;
        totalFinishing += f?.kali_jumlah_pesan ? biaya * qty : biaya;
    });

    const sla = Number(item?.harga_pengerjaan_snapshot) || 0;
    return hargaSatuan * qty + totalFinishing + sla;
};

const getRekomendasiSummary = (rek) => {
    const items = Array.isArray(rek?.items) ? rek.items : [];
    const totalProduk = items.reduce((sum, item) => sum + getRekomendasiItemSubtotal(item), 0);
    const totalSla = items.reduce((sum, item) => sum + (Number(item?.harga_pengerjaan_snapshot) || 0), 0);
    const ongkir = Number(rek?.harga_ongkir) || 0;
    const diskonVoucher = Number(rek?.diskon_voucher_nominal) || 0;
    const grandTotal = Math.max(0, totalProduk + ongkir - diskonVoucher);

    return { totalProduk, totalSla, ongkir, diskonVoucher, grandTotal };
};

const isImageFile = (file) => {
    const mime = (file?.mime_type || file?.tipe_file || '').toLowerCase();
    const name = (file?.nama_file || '').toLowerCase();
    return mime.startsWith('image/') || /\.(jpe?g|png|gif|webp|bmp)$/i.test(name);
};

const lampiranUrl = (file) => {
    if (file?.url) return file.url;
    if (file?.path_file) {
        const clean = String(file.path_file).replace(/^\/?storage\//, '');
        return `/storage/${clean}`;
    }
    if (file?.path) {
        const clean = String(file.path).replace(/^\/?storage\//, '');
        return `/storage/${clean}`;
    }
    return route('livechat.lampiran.download', file.id_lampiran);
};

const getReadReceipt = (msg) => {
    if (msg?.tipe_pengirim !== 'staf') return null;

    const readAt = msg?.waktu_dibaca || msg?.dibaca_pada || msg?.read_at || null;
    const isRead = Boolean(
        readAt ||
        msg?.sudah_dibaca ||
        msg?.status_baca === 'dibaca' ||
        msg?.status_pengiriman === 'dibaca'
    );

    if (isRead) {
        return {
            state: 'read',
            title: readAt ? `Dibaca ${formatJam(readAt)}` : 'Sudah dibaca',
        };
    }

    const isDelivered = Boolean(
        msg?.waktu_terkirim ||
        msg?.diterima_pada ||
        msg?.delivered_at ||
        msg?.status_baca === 'terkirim' ||
        msg?.status_pengiriman === 'terkirim' ||
        msg?.id_pesan_chat
    );

    if (isDelivered) {
        return { state: 'delivered', title: 'Terkirim (belum dibaca)' };
    }

    return { state: 'sent', title: 'Belum diterima' };
};

const getRoomLastMessage = (room) => {
    const fromRoom = room?.pesan_terakhir || room?.pesanTerakhir || null;
    if (props.activeRoom?.id_room === room?.id_room && localMessages.value.length > 0) {
        const lastLocal = localMessages.value[localMessages.value.length - 1];
        if (!fromRoom || String(lastLocal.id_pesan_chat) === String(fromRoom.id_pesan_chat)) {
            return { ...fromRoom, ...lastLocal };
        }
    }
    return fromRoom;
};

const isUrlOnly = (text) => {
    if (!text) return false;
    const trimmed = text.trim();
    return /^(https?:\/\/|www\.)\S+$/i.test(trimmed);
};

const getRoomPreviewText = (room) => {
    const last = getRoomLastMessage(room);
    if (!last) return 'Belum ada pesan';

    if (isMessageDeleted(last)) {
        return getDeletedLabel(last);
    }

    const jenis = (last.jenis_pesan || 'text').toLowerCase();
    const hasLampiran = Array.isArray(last.lampiran) && last.lampiran.length > 0;
    const isi = (last.isi_pesan || '').trim();

    if (jenis !== 'text' || hasLampiran || isUrlOnly(isi)) {
        return 'Lampiran';
    }

    return isi || 'Lampiran';
};

const getRoomLastReceipt = (room) => {
    const last = getRoomLastMessage(room);
    if (!last || last.tipe_pengirim !== 'staf') return null;
    return getReadReceipt(last);
};

const getRoomUnreadCount = (room) => {
    const raw = room?.unread_count ?? room?.jumlah_belum_dibaca ?? room?.belum_dibaca ?? 0;
    const n = Number(raw);
    return Number.isNaN(n) ? 0 : Math.max(0, n);
};

const scrollToBottom = async () => {
    await nextTick();
    if (messagesContainer.value) {
        messagesContainer.value.scrollTop = messagesContainer.value.scrollHeight;
    }
};

const markIncomingMessagesAsRead = () => {
    const room = props.activeRoom;
    if (!room || !localMessages.value.length) return;

    const unreadCustomerMessages = localMessages.value.filter((msg) => {
        if (msg?.tipe_pengirim !== 'customer') return false;
        const isRead = Boolean(
            msg?.waktu_dibaca ||
            msg?.dibaca_pada ||
            msg?.read_at ||
            msg?.sudah_dibaca ||
            msg?.status_baca === 'dibaca'
        );
        return !isRead && msg?.id_pesan_chat && !markedReadIds.has(msg.id_pesan_chat);
    });

    const latestUnread = unreadCustomerMessages[unreadCustomerMessages.length - 1];
    if (!latestUnread) return;

    unreadCustomerMessages.forEach((m) => markedReadIds.add(m.id_pesan_chat));

    const nowIso = new Date().toISOString();
    localMessages.value = localMessages.value.map((m) =>
        m.tipe_pengirim === 'customer' && !m.waktu_dibaca ? { ...m, waktu_dibaca: nowIso } : m
    );

    window.dispatchEvent(
        new CustomEvent('livechat:unread-updated', {
            detail: { delta: -unreadCustomerMessages.length },
        })
    );

    router.patch(
        route('livechat.pesan.baca', [room.id_room, latestUnread.id_pesan_chat]),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                window.dispatchEvent(new CustomEvent('livechat:unread-refresh'));
            },
        }
    );
};

const applyIncomingFiles = (incomingFiles) => {
    const list = Array.from(incomingFiles || []).filter(Boolean);
    if (!list.length) return;

    const normalized = list.map((file, idx) => {
        if (file.name) return file;
        const ext = (file.type?.split('/')[1] || 'png').replace('jpeg', 'jpg');
        return new File([file], `screenshot-${Date.now()}-${idx + 1}.${ext}`, {
            type: file.type || 'image/png',
        });
    });

    messageForm.files = [...messageForm.files, ...normalized];
    const first = messageForm.files[0];
    if (first.type?.startsWith('image/')) messageForm.jenis_pesan = 'gambar';
    else if (first.type?.startsWith('video/')) messageForm.jenis_pesan = 'video';
    else messageForm.jenis_pesan = 'dokumen';
};

const onFileChange = (e) => {
    messageForm.sumber_ambil = 'upload';
    applyIncomingFiles(e.target.files);
    e.target.value = '';
};

const onCameraChange = (e) => {
    messageForm.sumber_ambil = 'kamera';
    applyIncomingFiles(e.target.files);
    e.target.value = '';
};

const triggerUploadFile = () => {
    fileInputRef.value?.click();
};

const triggerCamera = () => {
    cameraInputRef.value?.click();
};

const sendCurrentLocation = () => {
    if (!props.activeRoom || locationProcessing.value) return;
    if (!navigator.geolocation) {
        alertStore.show('Browser tidak mendukung geolokasi.', 'error');
        return;
    }

    locationProcessing.value = true;
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            const lat = pos.coords.latitude;
            const lng = pos.coords.longitude;
            router.post(
                route('livechat.pesan.store', props.activeRoom.id_room),
                {
                    jenis_pesan: 'lokasi',
                    latitude: lat,
                    longitude: lng,
                    nama_lokasi: `Lokasi (${lat.toFixed(5)}, ${lng.toFixed(5)})`,
                    isi_pesan: `Lokasi saya: https://maps.google.com/?q=${lat},${lng}`,
                    balas_ke_id_pesan_chat: replyTo.value?.id_pesan_chat || null,
                },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        replyTo.value = null;
                        alertStore.show('Lokasi terkirim.', 'success');
                        void scrollToBottom();
                    },
                    onError: (errs) => alertStore.show(errs.error || 'Gagal mengirim lokasi.', 'error'),
                    onFinish: () => {
                        locationProcessing.value = false;
                    },
                }
            );
        },
        () => {
            locationProcessing.value = false;
            alertStore.show('Izin lokasi ditolak atau gagal diambil.', 'error');
        },
        { enableHighAccuracy: true, timeout: 10000 }
    );
};

const handlePaste = (e) => {
    const clipboard = e.clipboardData;
    if (!clipboard) return;

    const filesFromItems = Array.from(clipboard.items || [])
        .filter((item) => item.kind === 'file')
        .map((item) => item.getAsFile())
        .filter(Boolean);

    const files = filesFromItems.length ? filesFromItems : Array.from(clipboard.files || []);
    if (files.length) {
        e.preventDefault();
        messageForm.sumber_ambil = 'upload';
        applyIncomingFiles(files);
        alertStore.show(`${files.length} lampiran siap dikirim.`, 'success');
    }
};

const handleDragEnter = (e) => {
    if (!props.activeRoom) return;
    if (!Array.from(e.dataTransfer?.types || []).includes('Files')) return;
    e.preventDefault();
    dragCounter += 1;
    isDraggingFiles.value = true;
};

const handleDragOver = (e) => {
    if (!props.activeRoom) return;
    if (!Array.from(e.dataTransfer?.types || []).includes('Files')) return;
    e.preventDefault();
};

const handleDragLeave = (e) => {
    if (!props.activeRoom) return;
    e.preventDefault();
    dragCounter = Math.max(0, dragCounter - 1);
    if (dragCounter === 0) isDraggingFiles.value = false;
};

const handleDrop = (e) => {
    if (!props.activeRoom) return;
    e.preventDefault();
    dragCounter = 0;
    isDraggingFiles.value = false;
    const files = e.dataTransfer?.files;
    if (files?.length) {
        messageForm.sumber_ambil = 'upload';
        applyIncomingFiles(files);
    }
};

const sendMessage = () => {
    if (!props.activeRoom) return;
    if (!messageForm.isi_pesan.trim() && !messageForm.files.length) return;
    messageForm.balas_ke_id_pesan_chat = replyTo.value?.id_pesan_chat || null;
    messageForm.post(route('livechat.pesan.store', props.activeRoom.id_room), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            messageForm.reset();
            messageForm.jenis_pesan = 'text';
            messageForm.sumber_ambil = 'upload';
            replyTo.value = null;
            void scrollToBottom();
        },
        onError: (errs) => alertStore.show(errs.error || 'Gagal mengirim pesan.', 'error'),
    });
};

const openEditModal = (msg) => {
    if (!canModifyMessage(msg)) {
        alertStore.show('Pesan lebih dari 10 menit tidak dapat diubah.', 'error');
        return;
    }
    editingMessage.value = msg;
    editText.value = msg.isi_pesan || '';
};

const submitEditMessage = () => {
    if (!editingMessage.value) return;
    if (!canModifyMessage(editingMessage.value)) {
        alertStore.show('Batas waktu 10 menit untuk mengubah pesan sudah lewat.', 'error');
        editingMessage.value = null;
        return;
    }

    const targetId = editingMessage.value.id_pesan_chat;
    const nextText = editText.value;

    editProcessing.value = true;
    router.patch(
        route('livechat.pesan.update', targetId),
        { isi_pesan: nextText },
        {
            preserveScroll: true,
            onSuccess: () => {
                const nowIso = new Date().toISOString();
                localMessages.value = localMessages.value.map((m) =>
                    m.id_pesan_chat === targetId
                        ? { ...m, isi_pesan: nextText, waktu_diedit: nowIso }
                        : m
                );
                editingMessage.value = null;
                editText.value = '';
                alertStore.show('Pesan diperbarui.', 'success');
            },
            onError: (errs) => alertStore.show(errs.error || errs.isi_pesan || 'Gagal mengubah pesan.', 'error'),
            onFinish: () => {
                editProcessing.value = false;
            },
        }
    );
};

const confirmDeleteMessage = (msg) => {
    if (!canModifyMessage(msg)) {
        alertStore.show('Pesan lebih dari 10 menit tidak dapat dihapus.', 'error');
        return;
    }
    deletingMessage.value = msg;
};

const submitDeleteMessage = () => {
    if (!deletingMessage.value) return;
    if (!canModifyMessage(deletingMessage.value)) {
        alertStore.show('Batas waktu 10 menit untuk menghapus pesan sudah lewat.', 'error');
        deletingMessage.value = null;
        return;
    }

    const target = deletingMessage.value;
    const targetId = target.id_pesan_chat;

    deleteProcessing.value = true;
    router.delete(route('livechat.pesan.destroy', targetId), {
        preserveScroll: true,
        onSuccess: () => {
            const nowIso = new Date().toISOString();
            const patchedMsg = {
                ...target,
                isi_pesan: null,
                lampiran: [],
                rekomendasi: null,
                waktu_diedit: null,
                dihapus_pada: nowIso,
                deleted_at: nowIso,
                is_deleted: true,
            };

            localMessages.value = localMessages.value.map((m) =>
                m.id_pesan_chat === targetId ? patchedMsg : m
            );

            if (props.activeRoom?.id_room) {
                localRooms.value = localRooms.value.map((r) => {
                    if (r.id_room !== props.activeRoom.id_room) return r;
                    const last = r.pesan_terakhir || r.pesanTerakhir;
                    if (last && String(last.id_pesan_chat) === String(targetId)) {
                        return {
                            ...r,
                            pesan_terakhir: { ...last, ...patchedMsg },
                        };
                    }
                    return r;
                });
            }

            deletingMessage.value = null;
            alertStore.show('Pesan dihapus.', 'success');
        },
        onError: (errs) => alertStore.show(errs.error || 'Gagal menghapus pesan.', 'error'),
        onFinish: () => {
            deleteProcessing.value = false;
        },
    });
};

const ambilChat = () => {
    if (!props.activeRoom) return;
    useForm({}).post(route('livechat.rooms.ambil', props.activeRoom.id_room), {
        preserveScroll: true,
        onSuccess: () => alertStore.show('Room chat berhasil diambil.', 'success'),
        onError: (errs) => alertStore.show(errs.error || 'Gagal mengambil chat.', 'error'),
    });
};

const lepasChat = () => {
    if (!props.activeRoom) return;
    showLepasConfirm.value = false;
    useForm({}).post(route('livechat.rooms.lepas', props.activeRoom.id_room), {
        preserveScroll: true,
        onSuccess: () => alertStore.show('Room chat dilepas.', 'success'),
        onError: (errs) => alertStore.show(errs.error || 'Gagal melepas chat.', 'error'),
    });
};

const submitAlih = () => {
    if (!props.activeRoom) return;
    alihForm.post(route('livechat.rooms.alihkan', props.activeRoom.id_room), {
        preserveScroll: true,
        onSuccess: () => {
            showAlihModal.value = false;
            alihForm.reset();
            alertStore.show('Room chat dialihkan.', 'success');
        },
    });
};

const handleRekomendasiSubmitted = () => {
    replyTo.value = null;
    void scrollToBottom();
};

const toggleBintang = (idPesanChat) => {
    router.post(
        route('livechat.pesan.bintang', idPesanChat),
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                localMessages.value = localMessages.value.map((m) => {
                    if (m.id_pesan_chat !== idPesanChat) return m;
                    const hasStar = isMessageStarred(m);
                    return {
                        ...m,
                        bintang: hasStar ? [] : [{ user_id: currentUserId.value }],
                    };
                });
            },
        }
    );
};

watch(
    () => [props.activeRoom?.id_room, localMessages.value.length],
    () => {
        void scrollToBottom();
        markIncomingMessagesAsRead();
    },
    { immediate: true }
);

onMounted(() => {
    clockTimer = setInterval(() => {
        nowTick.value = Date.now();
    }, 15000);
});

onUnmounted(() => {
    if (clockTimer) clearInterval(clockTimer);
});

const handleRealtimePesanBaru = (e) => {
    const payload = e?.detail;
    const msg = payload?.pesan;
    const roomId = payload?.id_room ?? msg?.id_room;
    const activeRoomId = props.activeRoom?.id_room;

    if (!msg || !activeRoomId || String(roomId) !== String(activeRoomId)) return;

    const exists = localMessages.value.some(
        (m) => String(m.id_pesan_chat) === String(msg.id_pesan_chat)
    );
    if (!exists) {
        localMessages.value.push(msg);
        void scrollToBottom();
    }
};

onMounted(() => {
    window.addEventListener('livechat:pesan-baru', handleRealtimePesanBaru);
});

onUnmounted(() => {
    window.removeEventListener('livechat:pesan-baru', handleRealtimePesanBaru);
});
</script>

<template>
    <CustomAlertConfirm
        :show="showLepasConfirm"
        type="warning"
        title="Lepas Penanganan Room"
        message="Lepas room ini? Hanya diizinkan untuk Admin atau jika pesanan customer sudah proses_pengantaran / selesai."
        confirmText="Ya, Lepas"
        @close="showLepasConfirm = false"
        @confirm="lepasChat"
    />

    <CustomAlertConfirm
        :show="Boolean(deletingMessage)"
        type="warning"
        title="Hapus Pesan"
        message="Hapus pesan ini? Hanya bisa dilakukan dalam 10 menit setelah dikirim."
        confirmText="Ya, Hapus"
        @close="deletingMessage = null"
        @confirm="submitDeleteMessage"
    />

    <Head :title="activeRoom ? `Chat ${activeCustomerName}` : 'Live Chat'" />

    <StafLayout>
        <div class="px-2 py-2 lg:px-3 lg:py-2.5">
            <div class="flex flex-col w-full h-[calc(100dvh-5.5rem)] min-h-120 overflow-hidden border rounded-2xl bg-base-100 border-base-content/10 shadow-xs">
                <div class="flex flex-col w-full border-b lg:flex-row lg:items-stretch border-base-content/10 shrink-0">
                    <div
                        class="items-center gap-2.5 px-3.5 py-2.5 lg:w-64 xl:w-72 shrink-0 border-b lg:border-b-0 lg:border-r border-base-content/10"
                        :class="activeRoom ? 'hidden lg:flex' : 'flex'"
                    >
                        <span class="w-1 rounded-full h-7 bg-primary shrink-0" />
                        <Link :href="route('dashboard')" class="btn btn-sm btn-circle btn-ghost ring-1 ring-base-300 shrink-0">
                            <ArrowLeft class="w-4 h-4" />
                        </Link>
                        <h2 class="text-base font-bold truncate text-base-content">Live Chat</h2>
                    </div>

                    <div v-if="activeRoom" class="flex items-center justify-between flex-1 min-w-0 gap-3 px-4 py-2.5">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <Link
                                :href="route('livechat.rooms.index')"
                                class="flex lg:hidden btn btn-sm btn-circle btn-ghost ring-1 ring-base-300 shrink-0"
                                title="Daftar Room"
                            >
                                <ArrowLeft class="w-4 h-4" />
                            </Link>
                            <div class="flex items-center justify-center text-sm font-black rounded-full w-9 h-9 bg-primary/15 text-primary shrink-0">
                                {{ activeCustomerName.charAt(0).toUpperCase() }}
                            </div>
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="text-sm font-bold truncate text-base-content">
                                        {{ activeCustomerName }}
                                    </span>
                                    <span
                                        class="font-bold uppercase badge badge-xs shrink-0"
                                        :class="activeRoom.status_penanganan === 'ditangani' ? 'badge-success text-white' : 'badge-warning'"
                                    >
                                        {{ activeRoom.status_penanganan }}
                                    </span>
                                </div>
                                <p class="font-mono text-xs truncate text-base-content/60">
                                    {{ activeCustomerPhone }}
                                </p>
                            </div>
                        </div>

                        <CustomTableAction v-slot="{ close }" class="shrink-0">
                            <button
                                v-if="$can('live-chat', 'tambah') && !activeRoom.id_staf"
                                type="button"
                                @click="close(); ambilChat();"
                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left text-primary hover:bg-primary/10 transition"
                            >
                                <UserCheck class="w-4 h-4 shrink-0" />
                                <span>Ambil (Ya)</span>
                            </button>

                            <button
                                v-if="$can('live-chat', 'ubah') && activeRoom.id_staf && bisaDilepas"
                                type="button"
                                @click="close(); showLepasConfirm = true;"
                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left text-warning hover:bg-warning/10 transition"
                            >
                                <LogOut class="w-4 h-4 shrink-0" />
                                <span>Lepas</span>
                            </button>

                            <button
                                v-if="isAdmin"
                                type="button"
                                @click="close(); showAlihModal = true;"
                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left hover:bg-base-200 transition"
                            >
                                <ArrowRightLeft class="w-4 h-4 shrink-0" />
                                <span>Alihkan</span>
                            </button>

                            <Link
                                :href="route('livechat.rooms.riwayat', activeRoom.id_room)"
                                @click="close()"
                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left hover:bg-base-200 transition"
                            >
                                <History class="w-4 h-4 shrink-0" />
                                <span>Riwayat</span>
                            </Link>

                            <button
                                type="button"
                                @click="close(); toggleOnlyStarred();"
                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left hover:bg-base-200 transition"
                                :class="onlyStarred ? 'text-warning bg-warning/10' : ''"
                            >
                                <Star class="w-4 h-4 shrink-0" :class="onlyStarred ? 'fill-warning text-warning' : ''" />
                                <span>{{ onlyStarred ? 'Tampilkan Semua' : 'Bintang (Room Ini)' }}</span>
                            </button>
                        </CustomTableAction>
                    </div>
                </div>

                <div class="flex flex-col flex-1 min-h-0 overflow-hidden lg:flex-row">
                    <aside
                        class="flex-col w-full overflow-hidden border-b lg:w-64 xl:w-72 shrink-0 lg:border-b-0 lg:border-r border-base-content/10 bg-base-100"
                        :class="activeRoom ? 'hidden lg:flex' : 'flex flex-1 lg:flex-none lg:h-full'"
                    >
                        <div class="p-2.5 border-b border-base-content/10 shrink-0">
                            <label class="flex items-center gap-2 px-3 py-1.5 text-xs rounded-xl bg-base-200/70 border border-base-content/10 focus-within:border-primary">
                                <Search class="w-3.5 h-3.5 opacity-60 shrink-0" />
                                <input
                                    v-model="roomSearch"
                                    type="text"
                                    placeholder="Cari nama, no HP, atau room..."
                                    class="w-full bg-transparent outline-none"
                                />
                                <button v-if="roomSearch" type="button" @click="roomSearch = ''" class="opacity-60 hover:opacity-100">
                                    <X class="w-3.5 h-3.5" />
                                </button>
                            </label>
                        </div>

                        <div class="flex-1 overflow-y-auto divide-y divide-base-content/5">
                            <Link
                                v-for="room in roomList"
                                :key="room.id_room"
                                :href="route('livechat.rooms.show', room.id_room)"
                                class="flex items-center gap-2.5 px-3 py-2.5 transition hover:bg-base-200/70"
                                :class="activeRoom?.id_room === room.id_room ? 'bg-primary/10 border-l-4 border-l-primary' : ''"
                            >
                                <div class="flex items-center justify-center text-xs font-black rounded-full w-9 h-9 bg-primary/15 text-primary shrink-0">
                                    {{ (room.customer?.user?.name || room.customer?.nama || room.id_customer || 'C').charAt(0).toUpperCase() }}
                                </div>

                                <div class="flex-1 min-w-0">
                                    <div class="flex items-center justify-between gap-1.5">
                                        <span class="text-sm font-bold truncate">
                                            {{ room.customer?.user?.name || room.customer?.nama || room.id_customer }}
                                        </span>
                                        <span class="text-[10px] opacity-60 whitespace-nowrap shrink-0">
                                            {{ formatJam(getRoomLastMessage(room)?.created_at || room.waktu_pesan_terakhir) }}
                                        </span>
                                    </div>

                                    <div class="flex items-center justify-between gap-1.5 mt-0.5">
                                        <div class="flex items-center min-w-0 gap-1 text-xs opacity-75">
                                            <template v-if="getRoomLastReceipt(room)">
                                                <Check
                                                    v-if="getRoomLastReceipt(room).state === 'sent'"
                                                    class="w-3.5 h-3.5 shrink-0 opacity-75"
                                                />
                                                <CheckCheck
                                                    v-else-if="getRoomLastReceipt(room).state === 'delivered'"
                                                    class="w-3.5 h-3.5 shrink-0 opacity-75"
                                                />
                                                <CheckCheck
                                                    v-else
                                                    class="w-3.5 h-3.5 shrink-0 text-sky-500"
                                                />
                                            </template>
                                            <Ban
                                                v-if="isMessageDeleted(getRoomLastMessage(room))"
                                                class="w-3.5 h-3.5 shrink-0 opacity-75"
                                            />
                                            <span
                                                class="truncate"
                                                :class="isMessageDeleted(getRoomLastMessage(room)) ? 'italic opacity-80' : ''"
                                            >
                                                {{ getRoomPreviewText(room) }}
                                            </span>
                                        </div>

                                        <div class="flex items-center gap-1 shrink-0">
                                            <span
                                                v-if="getRoomUnreadCount(room) > 0"
                                                class="min-w-4.5 h-4.5 px-1 inline-flex items-center justify-center rounded-full bg-primary text-primary-content text-[10px] font-black"
                                            >
                                                {{ getRoomUnreadCount(room) > 99 ? '99+' : getRoomUnreadCount(room) }}
                                            </span>
                                            <span
                                                class="font-bold uppercase badge badge-xs"
                                                :class="room.status_penanganan === 'ditangani' ? 'badge-success text-white' : 'badge-warning'"
                                            >
                                                {{ room.status_penanganan }}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </Link>
                            <div v-if="!roomList.length" class="p-8 text-xs text-center opacity-60">
                                {{ roomSearch ? 'Room tidak ditemukan.' : 'Belum ada room chat.' }}
                            </div>
                        </div>
                    </aside>

                    <section
                        class="relative flex-col flex-1 min-w-0 min-h-0 overflow-hidden bg-[#efeae2] dark:bg-base-200/80"
                        :class="activeRoom ? 'flex' : 'hidden lg:flex'"
                    >
                        <div v-if="!activeRoom" class="flex flex-col items-center justify-center flex-1 p-12 text-center bg-base-100/70">
                            <div class="flex items-center justify-center w-16 h-16 mb-3 rounded-full bg-primary/10 text-primary">
                                <MessageSquare class="w-8 h-8" />
                            </div>
                            <p class="text-sm font-black tracking-wide uppercase text-base-content/70">
                                BikinCetak Live Chat
                            </p>
                            <p class="mt-1 text-xs text-base-content/50">
                                Pilih room chat di sebelah kiri untuk membuka percakapan.
                            </p>
                        </div>

                        <div
                            v-else
                            @dragenter="handleDragEnter"
                            @dragover="handleDragOver"
                            @dragleave="handleDragLeave"
                            @drop="handleDrop"
                            class="relative flex flex-col flex-1 min-h-0 overflow-hidden"
                        >
                            <div
                                v-if="isDraggingFiles"
                                class="absolute inset-0 z-30 flex flex-col items-center justify-center gap-2 pointer-events-none bg-primary/15 backdrop-blur-[2px] border-2 border-dashed border-primary"
                            >
                                <UploadCloud class="w-10 h-10 text-primary" />
                                <p class="text-sm font-black text-primary">Lepaskan file untuk melampirkan</p>
                            </div>

                            <div
                                ref="messagesContainer"
                                class="flex-1 min-h-0 px-3 py-3 space-y-2.5 overflow-y-auto md:px-5"
                            >
                                <div
                                    v-if="onlyStarred"
                                    class="flex items-center justify-between gap-2 px-3 py-1.5 text-xs rounded-xl bg-warning/15 text-base-content border border-warning/30"
                                >
                                    <span class="font-semibold">Menampilkan pesan berbintang di room ini</span>
                                    <button type="button" class="btn btn-ghost btn-xs" @click="onlyStarred = false">Reset</button>
                                </div>

                                <div
                                    v-if="onlyStarred && !displayedMessages.length"
                                    class="p-8 text-xs text-center border rounded-xl bg-base-100/80 text-base-content/70 border-base-content/10"
                                >
                                    Belum ada pesan berbintang di room ini.
                                </div>

                                <div
                                    v-for="msg in displayedMessages"
                                    :key="msg.id_pesan_chat"
                                    class="flex flex-col group"
                                    :class="msg.tipe_pengirim === 'staf' ? 'items-end' : 'items-start'"
                                >
                                    <div
                                        class="relative w-fit max-w-[90%] md:max-w-[80%] xl:max-w-[78%] px-3.5 py-2 rounded-xl shadow-xs"
                                        :class="msg.tipe_pengirim === 'staf'
                                            ? isMessageDeleted(msg)
                                                ? 'bg-primary/75 text-primary-content/90 rounded-tr-xs'
                                                : 'bg-primary text-primary-content rounded-tr-xs'
                                            : isMessageDeleted(msg)
                                                ? 'bg-base-100/85 text-base-content/70 border border-base-content/15 rounded-tl-xs'
                                                : 'bg-base-100 text-base-content border border-base-content/10 rounded-tl-xs'"
                                    >
                                        <template v-if="isMessageDeleted(msg)">
                                            <div class="flex items-end justify-end gap-2.5">
                                                <div class="flex items-center gap-2 text-xs italic opacity-90">
                                                    <Ban class="w-3.5 h-3.5 shrink-0 opacity-80" />
                                                    <span>{{ getDeletedLabel(msg) }}</span>
                                                </div>
                                                <span class="text-[10px] opacity-75 whitespace-nowrap shrink-0 leading-none pb-0.5">
                                                    {{ formatJam(msg.created_at) }}
                                                </span>
                                                <span
                                                    v-if="getReadReceipt(msg)"
                                                    :title="getReadReceipt(msg).title"
                                                    class="inline-flex items-center shrink-0 pb-0.5"
                                                >
                                                    <Check
                                                        v-if="getReadReceipt(msg).state === 'sent'"
                                                        class="w-3.5 h-3.5 opacity-80"
                                                    />
                                                    <CheckCheck
                                                        v-else-if="getReadReceipt(msg).state === 'delivered'"
                                                        class="w-3.5 h-3.5 opacity-80"
                                                    />
                                                    <CheckCheck
                                                        v-else
                                                        class="w-3.5 h-3.5 text-sky-200"
                                                    />
                                                </span>
                                            </div>
                                        </template>

                                        <template v-else>
                                            <div
                                                v-if="msg.balas_ke"
                                                class="px-2.5 py-1.5 mb-1.5 text-xs rounded-md border-l-4"
                                                :class="msg.tipe_pengirim === 'staf' ? 'bg-black/15 border-white/85' : 'bg-base-200 border-primary'"
                                            >
                                                <p class="line-clamp-2 opacity-90">
                                                    {{ isMessageDeleted(msg.balas_ke) ? getDeletedLabel(msg.balas_ke) : (msg.balas_ke.isi_pesan || 'Lampiran') }}
                                                </p>
                                            </div>

                                            <div v-if="msg.lampiran?.length" class="mb-1.5 space-y-1.5">
                                                <div v-for="file in msg.lampiran" :key="file.id_lampiran">
                                                    <a
                                                        v-if="isImageFile(file)"
                                                        :href="lampiranUrl(file)"
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        class="block overflow-hidden rounded-lg"
                                                    >
                                                        <img
                                                            :src="lampiranUrl(file)"
                                                            :alt="file.nama_file"
                                                            class="object-cover max-w-full rounded-lg max-h-64"
                                                        />
                                                    </a>
                                                    <a
                                                        v-else
                                                        :href="route('livechat.lampiran.download', file.id_lampiran)"
                                                        class="flex items-center gap-2 px-3 py-1.5 text-xs rounded-lg"
                                                        :class="msg.tipe_pengirim === 'staf' ? 'bg-black/15' : 'bg-base-200 border border-base-content/10'"
                                                    >
                                                        <FileText class="w-3.5 h-3.5 shrink-0" />
                                                        <span class="truncate">{{ file.nama_file }}</span>
                                                    </a>
                                                </div>
                                            </div>

                                            <a
                                                v-if="msg.jenis_pesan === 'lokasi' && msg.latitude && msg.longitude"
                                                :href="`https://maps.google.com/?q=${msg.latitude},${msg.longitude}`"
                                                target="_blank"
                                                rel="noreferrer"
                                                class="inline-flex items-center gap-1.5 mb-1 text-xs font-bold underline"
                                            >
                                                <MapPin class="w-3.5 h-3.5" />
                                                <span>{{ msg.nama_lokasi || 'Buka di Google Maps' }}</span>
                                            </a>

                                            <!-- Rekomendasi Produk Detail (Tanpa Gambar Produk) -->
                                            <div
                                                v-if="msg.rekomendasi"
                                                class="p-3.5 mt-1 mb-2 space-y-3 text-xs border rounded-2xl bg-base-100 text-base-content border-base-content/15 w-full min-w-72 max-w-md shadow-xs"
                                            >
                                                <div class="flex items-start justify-between gap-2 pb-2 border-b border-base-200">
                                                    <div>
                                                        <span class="text-[10px] font-black uppercase tracking-wider text-primary block">
                                                            Rekomendasi Produk
                                                        </span>
                                                        <span v-if="msg.rekomendasi.id_rekomendasi" class="font-mono text-[10px] opacity-60">
                                                            {{ msg.rekomendasi.id_rekomendasi }}
                                                        </span>
                                                    </div>
                                                    <span class="font-bold uppercase badge badge-xs badge-primary shrink-0">
                                                        {{ msg.rekomendasi.status_respon || 'menunggu' }}
                                                    </span>
                                                </div>

                                                <div class="space-y-2.5">
                                                    <div
                                                        v-for="(item, idx) in (msg.rekomendasi.items || [])"
                                                        :key="item.id || idx"
                                                        class="p-2.5 space-y-1.5 border rounded-xl bg-base-200/40 border-base-200"
                                                    >
                                                        <div class="flex items-start justify-between gap-2">
                                                            <div class="min-w-0">
                                                                <p class="font-black leading-snug text-base-content">
                                                                    {{ item.nama_produk_snapshot }}
                                                                </p>
                                                                <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                                                                    <span
                                                                        v-if="Number(item.total_diskon_snapshot) > 0"
                                                                        class="font-mono text-[10px] line-through text-error/70"
                                                                    >
                                                                        {{ formatRp(item.harga_dasar_awal_snapshot) }}
                                                                    </span>
                                                                    <span class="font-mono text-[11px] font-bold text-primary">
                                                                        {{ formatRp(item.harga_satuan_snapshot) }} / pcs
                                                                    </span>
                                                                </div>
                                                            </div>
                                                            <span class="px-2 py-0.5 text-[10px] font-black uppercase rounded-md bg-base-100 border border-base-300 shrink-0">
                                                                {{ item.jumlah }} PCS
                                                            </span>
                                                        </div>

                                                        <div v-if="item.estimasi_pengerjaan_snapshot || Number(item.harga_pengerjaan_snapshot) > 0" class="flex flex-wrap gap-1">
                                                            <span class="inline-flex items-center px-2 py-0.5 text-[10px] font-bold rounded-md bg-warning/15 text-warning-content">
                                                                {{ item.estimasi_pengerjaan_snapshot || 'Reguler' }}
                                                                <template v-if="Number(item.harga_pengerjaan_snapshot) > 0">
                                                                    (+ {{ formatRp(item.harga_pengerjaan_snapshot) }})
                                                                </template>
                                                            </span>
                                                        </div>

                                                        <div
                                                            v-if="Object.keys(parseJsonObject(item.atribut_custom_snapshot)).length"
                                                            class="space-y-0.5 text-[10px] text-base-content/80"
                                                        >
                                                            <div
                                                                v-for="(val, key) in parseJsonObject(item.atribut_custom_snapshot)"
                                                                :key="key"
                                                                class="flex justify-between gap-2"
                                                            >
                                                                <span class="opacity-70">{{ key }}</span>
                                                                <span class="font-bold text-right">{{ val }}</span>
                                                            </div>
                                                        </div>

                                                        <div
                                                            v-if="parseJsonList(item.finishing).length"
                                                            class="space-y-0.5 pt-1 border-t border-base-300/60 text-[10px]"
                                                        >
                                                            <div
                                                                v-for="(fin, fIdx) in parseJsonList(item.finishing)"
                                                                :key="fin.id || fIdx"
                                                                class="flex items-center justify-between gap-2 font-semibold tracking-wide uppercase opacity-80"
                                                            >
                                                                <span class="truncate">{{ fin.nama_finishing_snapshot }}</span>
                                                                <span class="font-mono shrink-0">
                                                                    {{ fin.tipe === 'persen' ? `${fin.harga_finishing_snapshot}%` : formatRp(fin.harga_finishing_snapshot) }}
                                                                </span>
                                                            </div>
                                                        </div>

                                                        <p v-if="item.catatan" class="text-[10px] italic opacity-70 border-l-2 border-primary/40 pl-2">
                                                            "{{ item.catatan }}"
                                                        </p>

                                                        <div class="flex items-end justify-between pt-1.5 border-t border-base-300/60">
                                                            <span class="text-[9px] uppercase tracking-wider opacity-50">*Termasuk biaya jasa</span>
                                                            <span class="font-mono text-xs font-black text-primary">
                                                                {{ formatRp(getRekomendasiItemSubtotal(item)) }}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </div>

                                                <div class="p-2.5 space-y-1 border rounded-xl bg-base-100 border-base-200 text-[11px]">
                                                    <div class="flex justify-between gap-2">
                                                        <span class="text-[10px] font-bold uppercase opacity-60">Pengiriman</span>
                                                        <span class="font-bold text-right uppercase">
                                                            {{ msg.rekomendasi.ekspedisi_nama || 'Ambil di Toko' }}
                                                            <template v-if="msg.rekomendasi.ekspedisi_layanan">
                                                                - {{ msg.rekomendasi.ekspedisi_layanan }}
                                                            </template>
                                                        </span>
                                                    </div>
                                                    <div v-if="msg.rekomendasi.kode_voucher" class="flex justify-between gap-2">
                                                        <span class="text-[10px] font-bold uppercase opacity-60">Voucher</span>
                                                        <span class="font-mono font-bold text-success">{{ msg.rekomendasi.kode_voucher }}</span>
                                                    </div>
                                                    <p v-if="msg.rekomendasi.catatan_rekomendasi" class="pt-1 text-[11px] opacity-80 whitespace-pre-line">
                                                        {{ msg.rekomendasi.catatan_rekomendasi }}
                                                    </p>
                                                </div>

                                                <div class="p-2.5 space-y-1 border rounded-xl bg-base-200/30 border-base-200 text-[11px]">
                                                    <div class="flex justify-between">
                                                        <span class="opacity-70">Total Produk</span>
                                                        <span class="font-mono font-bold">{{ formatRp(getRekomendasiSummary(msg.rekomendasi).totalProduk) }}</span>
                                                    </div>
                                                    <div class="flex justify-between">
                                                        <span class="opacity-70">Biaya Pengerjaan</span>
                                                        <span class="font-mono font-bold text-primary">+ {{ formatRp(getRekomendasiSummary(msg.rekomendasi).totalSla) }}</span>
                                                    </div>
                                                    <div class="flex justify-between">
                                                        <span class="opacity-70">Ongkos Kirim</span>
                                                        <span class="font-mono font-bold text-primary">+ {{ formatRp(getRekomendasiSummary(msg.rekomendasi).ongkir) }}</span>
                                                    </div>
                                                    <div v-if="getRekomendasiSummary(msg.rekomendasi).diskonVoucher > 0" class="flex justify-between">
                                                        <span class="opacity-70">Diskon Voucher</span>
                                                        <span class="font-mono font-bold text-error">- {{ formatRp(getRekomendasiSummary(msg.rekomendasi).diskonVoucher) }}</span>
                                                    </div>
                                                    <div class="flex items-baseline justify-between pt-1.5 mt-1 border-t border-dashed border-base-300">
                                                        <span class="text-[10px] font-black uppercase tracking-wider opacity-70">Total Tagihan</span>
                                                        <span class="font-mono text-sm font-black text-primary">
                                                            {{ formatRp(getRekomendasiSummary(msg.rekomendasi).grandTotal) }}
                                                        </span>
                                                    </div>
                                                </div>

                                                <div class="flex flex-wrap gap-2 pt-0.5">
                                                    <Link
                                                        v-if="!msg.rekomendasi.id_penawaran_terkait"
                                                        method="post"
                                                        as="button"
                                                        :href="route('livechat.rekomendasi.convertPenawaran', msg.rekomendasi.id_rekomendasi)"
                                                        class="btn btn-xs btn-outline"
                                                    >
                                                        Jadi Penawaran
                                                    </Link>
                                                    <Link
                                                        v-if="!msg.rekomendasi.id_pesan_terkait"
                                                        method="post"
                                                        as="button"
                                                        :href="route('livechat.rekomendasi.convertSO', msg.rekomendasi.id_rekomendasi)"
                                                        class="btn btn-xs btn-primary"
                                                    >
                                                        Jadi Pesanan (SO)
                                                    </Link>
                                                </div>
                                            </div>

                                            <div class="flex items-end justify-end gap-2">
                                                <p v-if="msg.isi_pesan" class="mr-auto text-sm leading-snug whitespace-pre-wrap wrap-break-word">
                                                    {{ msg.isi_pesan }}
                                                </p>
                                                <span class="text-[10px] opacity-75 whitespace-nowrap shrink-0 leading-none pb-0.5">
                                                    {{ msg.waktu_diedit ? 'diedit ' : '' }}{{ formatJam(msg.created_at) }}
                                                </span>
                                                <span
                                                    v-if="getReadReceipt(msg)"
                                                    :title="getReadReceipt(msg).title"
                                                    class="inline-flex items-center shrink-0 pb-0.5"
                                                >
                                                    <Check
                                                        v-if="getReadReceipt(msg).state === 'sent'"
                                                        class="w-3.5 h-3.5 opacity-80"
                                                    />
                                                    <CheckCheck
                                                        v-else-if="getReadReceipt(msg).state === 'delivered'"
                                                        class="w-3.5 h-3.5 opacity-80"
                                                    />
                                                    <CheckCheck
                                                        v-else
                                                        class="w-3.5 h-3.5 text-sky-200"
                                                    />
                                                </span>
                                            </div>
                                        </template>
                                    </div>

                                    <div
                                        v-if="!isMessageDeleted(msg)"
                                        class="flex items-center gap-0.5 mt-0.5 px-1 opacity-0 group-hover:opacity-100 transition-opacity"
                                    >
                                        <button
                                            type="button"
                                            @click="replyTo = msg"
                                            class="btn btn-ghost btn-xs btn-square"
                                            title="Balas"
                                        >
                                            <CornerUpLeft class="w-3 h-3" />
                                        </button>
                                        <button
                                            type="button"
                                            @click="toggleBintang(msg.id_pesan_chat)"
                                            class="btn btn-ghost btn-xs btn-square"
                                            title="Bintangi"
                                        >
                                            <Star class="w-3 h-3" :class="isMessageStarred(msg) ? 'fill-warning text-warning' : ''" />
                                        </button>
                                        <template v-if="canModifyMessage(msg)">
                                            <button
                                                type="button"
                                                @click="openEditModal(msg)"
                                                class="btn btn-ghost btn-xs btn-square"
                                                title="Edit (maks 10 menit)"
                                            >
                                                <Pencil class="w-3 h-3" />
                                            </button>
                                            <button
                                                type="button"
                                                @click="confirmDeleteMessage(msg)"
                                                class="btn btn-ghost btn-xs btn-square text-error"
                                                title="Hapus (maks 10 menit)"
                                            >
                                                <Trash2 class="w-3 h-3" />
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>

                            <div class="px-3 py-2 border-t shrink-0 border-base-content/10 bg-base-100/90 backdrop-blur-md">
                                <div class="w-full overflow-hidden border rounded-2xl bg-base-100 border-base-content/15">
                                    <input ref="fileInputRef" type="file" multiple class="hidden" @change="onFileChange" />
                                    <input ref="cameraInputRef" type="file" accept="image/*" capture="environment" class="hidden" @change="onCameraChange" />

                                    <div v-if="replyTo || messageForm.files.length" class="flex flex-wrap items-center gap-2 px-3 py-1.5 border-b bg-base-200/80 border-base-content/10">
                                        <span v-if="replyTo" class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs rounded-xl bg-base-100 border border-base-content/10 max-w-xs">
                                            <CornerUpLeft class="w-3 h-3 text-primary shrink-0" />
                                            <span class="truncate">{{ isMessageDeleted(replyTo) ? getDeletedLabel(replyTo) : (replyTo.isi_pesan || 'Lampiran') }}</span>
                                            <button type="button" @click="replyTo = null"><X class="w-3 h-3" /></button>
                                        </span>
                                        <span v-for="(file, i) in messageForm.files" :key="i" class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs font-bold rounded-xl bg-primary/10 text-primary">
                                            <span class="truncate max-w-40">{{ file.name }}</span>
                                            <button type="button" @click="messageForm.files = messageForm.files.filter((_, idx) => idx !== i)">
                                                <X class="w-3 h-3" />
                                            </button>
                                        </span>
                                    </div>

                                    <form @submit.prevent="sendMessage" class="flex items-center gap-2 px-2.5 py-2">
                                        <CustomTableAction v-slot="{ close }" class="shrink-0">
                                            <button
                                                type="button"
                                                @click="close(); triggerUploadFile();"
                                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left hover:bg-base-200 transition"
                                            >
                                                <Paperclip class="w-4 h-4 shrink-0" />
                                                <span>Upload File</span>
                                            </button>

                                            <button
                                                type="button"
                                                @click="close(); triggerCamera();"
                                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left hover:bg-base-200 transition"
                                            >
                                                <Camera class="w-4 h-4 shrink-0" />
                                                <span>Kamera</span>
                                            </button>

                                            <button
                                                type="button"
                                                :disabled="locationProcessing"
                                                @click="close(); sendCurrentLocation();"
                                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left hover:bg-base-200 transition disabled:opacity-50"
                                            >
                                                <MapPin class="w-4 h-4 shrink-0" />
                                                <span>{{ locationProcessing ? 'Mengambil Lokasi...' : 'Lokasi' }}</span>
                                            </button>

                                            <button
                                                v-if="$can('live-chat', 'tambah')"
                                                type="button"
                                                @click="close(); showRekomendasiModal = true;"
                                                class="flex items-center w-full gap-2.5 px-4 py-2.5 text-xs font-semibold text-left text-primary hover:bg-primary/10 transition"
                                            >
                                                <PackagePlus class="w-4 h-4 shrink-0" />
                                                <span>Produk</span>
                                            </button>
                                        </CustomTableAction>

                                        <input
                                            v-model="messageForm.isi_pesan"
                                            type="text"
                                            @paste="handlePaste"
                                            :placeholder="`Balas ke ${activeCustomerName} (drag & drop / Ctrl+V)...`"
                                            class="flex-1 min-w-0 input input-bordered input-sm md:input-md rounded-xl bg-base-200/60 focus:outline-primary"
                                        />

                                        <button
                                            type="submit"
                                            :disabled="messageForm.processing || (!messageForm.isi_pesan.trim() && !messageForm.files.length)"
                                            class="px-4 font-black uppercase btn btn-primary btn-sm md:btn-md rounded-xl shrink-0"
                                        >
                                            <Send class="w-4 h-4" />
                                            <span class="hidden sm:inline">Kirim</span>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>
        </div>

        <div v-if="editingMessage" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
            <div class="w-full max-w-md p-6 space-y-4 border shadow-2xl rounded-2xl bg-base-100 border-base-300">
                <h3 class="text-lg font-bold">Edit Pesan</h3>
                <form @submit.prevent="submitEditMessage" class="space-y-4">
                    <textarea
                        v-model="editText"
                        rows="3"
                        class="w-full textarea textarea-bordered rounded-xl"
                        placeholder="Ubah isi pesan..."
                    />
                    <div class="flex justify-end gap-2">
                        <CustomButton type="button" variant="secondary" @click="editingMessage = null">Batal</CustomButton>
                        <CustomButton type="submit" :disabled="editProcessing || !editText.trim()">Simpan</CustomButton>
                    </div>
                </form>
            </div>
        </div>

        <RekomendasiProdukModal
            :show="showRekomendasiModal"
            :activeRoom="activeRoom"
            :replyToId="replyTo?.id_pesan_chat || null"
            :vouchers="page.props.vouchers || []"
            :kurirRajaOngkir="page.props.kurirRajaOngkir || {}"
            :kurirLainnya="page.props.kurirLainnya || {}"
            @close="showRekomendasiModal = false"
            @submitted="handleRekomendasiSubmitted"
        />

        <div v-if="showAlihModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
            <div class="w-full max-w-md p-6 space-y-4 border shadow-2xl rounded-2xl bg-base-100 border-base-300">
                <h3 class="text-lg font-bold">Alihkan Penanganan Room</h3>
                <form @submit.prevent="submitAlih" class="space-y-4">
                    <CustomSelect v-model="alihForm.id_staf_tujuan" label="Pilih Staf Tujuan" :options="stafList" labelKey="id_staf" valueKey="id_staf" />
                    <CustomInput v-model="alihForm.alasan" label="Alasan Pengalihan" />
                    <div class="flex justify-end gap-2">
                        <CustomButton type="button" variant="secondary" @click="showAlihModal = false">Batal</CustomButton>
                        <CustomButton type="submit" :disabled="alihForm.processing">Simpan</CustomButton>
                    </div>
                </form>
            </div>
        </div>
    </StafLayout>
</template>
