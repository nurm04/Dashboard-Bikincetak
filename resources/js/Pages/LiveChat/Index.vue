<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Paperclip, Send, PackagePlus, Star, History, UserCheck, LogOut, ArrowRightLeft } from 'lucide-vue-next';
import { alertStore } from '@/Utils/alertStore';
import StafLayout from '@/Layouts/StafLayout.vue';
import CustomButton from '@/Components/Form/CustomButton.vue';
import CustomInput from '@/Components/Form/CustomInput.vue';
import CustomSelect from '@/Components/Form/CustomSelect.vue';
import CustomAlertConfirm from '@/Components/CustomAlertConfirm.vue';

const props = defineProps({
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

const replyTo = ref(null);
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

const rekomendasiForm = useForm({
    catatan_rekomendasi: '',
    ekspedisi_nama: '',
    ekspedisi_layanan: '',
    harga_ongkir: 0,
    items: [
        {
            id_sku: '',
            nama_produk_snapshot: '',
            jumlah: 1,
            harga_satuan_snapshot: 0,
            estimasi_pengerjaan_snapshot: 'Reguler',
            catatan: '',
        },
    ],
});

const addRekomendasiItem = () => {
    rekomendasiForm.items.push({
        id_sku: '',
        nama_produk_snapshot: '',
        jumlah: 1,
        harga_satuan_snapshot: 0,
        estimasi_pengerjaan_snapshot: 'Reguler',
        catatan: '',
    });
};

const onFileChange = (e) => {
    const files = Array.from(e.target.files || []);
    if (!files.length) return;
    messageForm.files = files;
    if (files[0].type.startsWith('image/')) messageForm.jenis_pesan = 'gambar';
    else if (files[0].type.startsWith('video/')) messageForm.jenis_pesan = 'video';
    else messageForm.jenis_pesan = 'dokumen';
};

const sendMessage = () => {
    if (!props.activeRoom) return;
    messageForm.balas_ke_id_pesan_chat = replyTo.value?.id_pesan_chat || null;
    messageForm.post(route('livechat.pesan.store', props.activeRoom.id_room), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            messageForm.reset();
            replyTo.value = null;
        },
        onError: (errs) => alertStore.show(errs.error || 'Gagal mengirim pesan.', 'error'),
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

const submitRekomendasi = () => {
    if (!props.activeRoom) return;
    rekomendasiForm.post(route('livechat.rekomendasi.store', props.activeRoom.id_room), {
        preserveScroll: true,
        onSuccess: () => {
            showRekomendasiModal.value = false;
            rekomendasiForm.reset();
            alertStore.show('Rekomendasi produk terkirim.', 'success');
        },
        onError: (errs) => alertStore.show(errs.error || 'Gagal mengirim rekomendasi.', 'error'),
    });
};

const toggleBintang = (idPesanChat) => {
    useForm({}).post(route('livechat.pesan.bintang', idPesanChat), {
        preserveScroll: true,
    });
};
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

    <Head :title="activeRoom ? `Chat ${activeRoom.customer?.user?.name || activeRoom.id_room}` : 'Live Chat'" />

    <StafLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between w-full gap-3">
                <div class="flex items-center gap-3">
                    <Link :href="route('dashboard')" class="btn btn-sm btn-circle btn-ghost ring-1 ring-base-300">
                        <ArrowLeft class="w-4 h-4" />
                    </Link>

                    <div v-if="activeRoom">
                        <div class="flex items-center gap-2">
                            <h2 class="text-lg font-bold text-base-content">
                                {{ activeRoom.customer?.user?.name || activeRoom.id_customer }}
                            </h2>
                            <span
                                class="px-2 py-0.5 rounded-md text-[10px] font-bold uppercase border"
                                :class="activeRoom.status_penanganan === 'ditangani'
                                    ? 'bg-success/10 text-success border-success/20'
                                    : 'bg-warning/10 text-warning border-warning/20'"
                            >
                                {{ activeRoom.status_penanganan }}
                            </span>
                        </div>
                        <p class="text-[11px] font-mono text-base-content/50">
                            {{ activeRoom.id_room }} • {{ activeRoom.customer?.user?.no_hp || '-' }} • Pegangan: {{ activeRoom.staf?.user?.name || 'Belum diambil' }}
                        </p>
                    </div>
                    <h2 v-else class="text-lg font-bold text-base-content">Live Chat</h2>
                </div>

                <div v-if="activeRoom" class="flex flex-wrap items-center gap-2">
                    <CustomButton
                        v-if="$can('live-chat', 'tambah') && !activeRoom.id_staf"
                        variant="primary"
                        @click="ambilChat"
                    >
                        <template #icon><UserCheck class="w-4 h-4" /></template>
                        Ambil (Ya)
                    </CustomButton>

                    <CustomButton
                        v-if="$can('live-chat', 'ubah') && activeRoom.id_staf && bisaDilepas"
                        variant="secondary"
                        @click="showLepasConfirm = true"
                    >
                        <template #icon><LogOut class="w-4 h-4" /></template>
                        Lepas
                    </CustomButton>

                    <CustomButton
                        v-if="isAdmin"
                        variant="secondary"
                        @click="showAlihModal = true"
                    >
                        <template #icon><ArrowRightLeft class="w-4 h-4" /></template>
                        Alihkan
                    </CustomButton>

                    <Link
                        :href="route('livechat.rooms.riwayat', activeRoom.id_room)"
                        class="font-bold btn btn-sm btn-ghost ring-1 ring-base-300"
                    >
                        <History class="w-4 h-4 mr-1" />
                        Riwayat
                    </Link>

                    <Link
                        :href="route('livechat.pesan.bintang.index')"
                        class="font-bold btn btn-sm btn-ghost ring-1 ring-base-300"
                    >
                        Bintang
                    </Link>
                </div>
            </div>
        </template>

        <div class="px-4 py-6 mx-auto max-w-7xl sm:px-6 lg:px-8">
            <div v-if="!activeRoom" class="p-16 text-center border shadow-xl rounded-2xl bg-base-100 border-base-300">
                <p class="text-sm font-bold tracking-widest uppercase text-base-content/50">
                    Pilih room chat dari lonceng di navbar untuk membuka percakapan
                </p>
            </div>

            <div v-else class="flex flex-col border shadow-2xl rounded-2xl bg-base-100 border-base-300 h-[76vh]">
                <!-- Area Bubble Chat -->
                <div class="flex-1 p-5 space-y-4 overflow-y-auto bg-base-200/30">
                    <div
                        v-for="msg in messages"
                        :key="msg.id_pesan_chat"
                        class="flex"
                        :class="msg.tipe_pengirim === 'staf' ? 'justify-end' : 'justify-start'"
                    >
                        <div
                            class="max-w-xl px-4 py-3 border shadow-sm rounded-2xl"
                            :class="msg.tipe_pengirim === 'staf'
                                ? 'bg-primary text-primary-content border-primary/20'
                                : 'bg-base-100 text-base-content border-base-300'"
                        >
                            <div v-if="msg.balas_ke" class="px-3 py-1.5 mb-2 text-xs rounded-lg bg-black/10">
                                Balasan: {{ msg.balas_ke.isi_pesan || msg.balas_ke.jenis_pesan }}
                            </div>

                            <p v-if="msg.isi_pesan" class="text-sm whitespace-pre-line">{{ msg.isi_pesan }}</p>

                            <div v-if="msg.lampiran?.length" class="mt-2 space-y-1">
                                <a
                                    v-for="file in msg.lampiran"
                                    :key="file.id_lampiran"
                                    :href="route('livechat.lampiran.download', file.id_lampiran)"
                                    class="block text-xs font-bold underline"
                                >
                                    {{ file.nama_file }}
                                </a>
                            </div>

                            <div v-if="msg.rekomendasi" class="p-3 mt-2 text-xs border rounded-xl bg-base-100 text-base-content border-base-300">
                                <div class="flex items-center justify-between font-bold">
                                    <span>Rekomendasi Produk</span>
                                    <span class="uppercase badge badge-sm">{{ msg.rekomendasi.status_respon }}</span>
                                </div>
                                <ul class="mt-2 space-y-1 list-disc list-inside">
                                    <li v-for="item in msg.rekomendasi.items" :key="item.id">
                                        {{ item.nama_produk_snapshot }} x{{ item.jumlah }}
                                    </li>
                                </ul>
                                <div class="flex flex-wrap gap-2 mt-3">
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

                            <div class="flex items-center justify-end gap-2 mt-2 text-[10px] opacity-75">
                                <button type="button" @click="replyTo = msg" class="hover:underline">Balas</button>
                                <button type="button" @click="toggleBintang(msg.id_pesan_chat)" title="Bintangi">
                                    <Star class="w-3 h-3" :class="msg.bintang?.length ? 'fill-current text-warning' : ''" />
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Composer -->
                <div class="p-4 border-t border-base-300 bg-base-100 rounded-b-2xl">
                    <div v-if="replyTo" class="flex items-center justify-between px-3 py-2 mb-2 text-xs rounded-xl bg-base-200">
                        <span class="truncate">Membalas: <strong>{{ replyTo.isi_pesan || replyTo.jenis_pesan }}</strong></span>
                        <button type="button" class="font-bold text-error" @click="replyTo = null">Batal</button>
                    </div>

                    <form @submit.prevent="sendMessage" class="flex items-center gap-2">
                        <label class="cursor-pointer btn btn-sm btn-ghost btn-circle ring-1 ring-base-300">
                            <Paperclip class="w-4 h-4" />
                            <input type="file" multiple class="hidden" @change="onFileChange" />
                        </label>

                        <CustomButton
                            v-if="$can('live-chat', 'tambah')"
                            type="button"
                            variant="secondary"
                            @click="showRekomendasiModal = true"
                        >
                            <template #icon><PackagePlus class="w-4 h-4" /></template>
                            Produk
                        </CustomButton>

                        <input
                            v-model="messageForm.isi_pesan"
                            type="text"
                            placeholder="Ketik pesan..."
                            class="flex-1 input input-bordered input-sm rounded-xl"
                        />

                        <CustomButton type="submit" :disabled="messageForm.processing">
                            <template #icon><Send class="w-4 h-4" /></template>
                            Kirim
                        </CustomButton>
                    </form>
                </div>
            </div>
        </div>

        <!-- Modal Rekomendasi Produk -->
        <div v-if="showRekomendasiModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
            <div class="w-full max-w-2xl p-6 space-y-4 border shadow-2xl rounded-2xl bg-base-100 border-base-300 max-h-[90vh] overflow-y-auto">
                <h3 class="text-lg font-bold">Kirim Rekomendasi Produk ke Room</h3>
                <form @submit.prevent="submitRekomendasi" class="space-y-4">
                    <div v-for="(item, idx) in rekomendasiForm.items" :key="idx" class="p-4 space-y-3 border rounded-xl border-base-300">
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <CustomInput v-model="item.id_sku" label="ID SKU" placeholder="SKU-..." />
                            <CustomInput v-model="item.nama_produk_snapshot" label="Nama Produk" placeholder="Contoh: Banner Flexi 280g" />
                            <CustomInput v-model="item.jumlah" type="number" label="Jumlah (Qty)" />
                            <CustomInput v-model="item.harga_satuan_snapshot" type="number" label="Harga Satuan" />
                        </div>
                        <CustomInput v-model="item.catatan" label="Catatan Item" placeholder="Opsional" />
                    </div>

                    <button type="button" class="btn btn-xs btn-ghost" @click="addRekomendasiItem">+ Tambah Item</button>
                    <CustomInput v-model="rekomendasiForm.catatan_rekomendasi" label="Catatan Rekomendasi" />

                    <div class="flex justify-end gap-2 pt-2">
                        <CustomButton type="button" variant="secondary" @click="showRekomendasiModal = false">Batal</CustomButton>
                        <CustomButton type="submit" :disabled="rekomendasiForm.processing">Kirim ke Chat</CustomButton>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Alihkan Staf (Admin) -->
        <div v-if="showAlihModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
            <div class="w-full max-w-md p-6 space-y-4 border shadow-2xl rounded-2xl bg-base-100 border-base-300">
                <h3 class="text-lg font-bold">Alihkan Penanganan Room</h3>
                <form @submit.prevent="submitAlih" class="space-y-4">
                    <CustomSelect
                        v-model="alihForm.id_staf_tujuan"
                        label="Pilih Staf Tujuan"
                        :options="stafList"
                        labelKey="id_staf"
                        valueKey="id_staf"
                    />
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
