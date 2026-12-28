<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { X } from 'lucide-vue-next';
import { alertStore } from '@/Utils/alertStore';
import CustomButton from '@/Components/Form/CustomButton.vue';
import CustomInput from '@/Components/Form/CustomInput.vue';
import CustomInputNumber from '@/Components/Form/CustomInputNumber.vue';
import CustomSelect from '@/Components/Form/CustomSelect.vue';
import CustomSelectSearch from '@/Components/Form/CustomSelectSearch.vue';
import CustomTextarea from '@/Components/Form/CustomTextarea.vue';

import OrderFormCard from '../../Pesan/Partials/OrderFormCard.vue';
import OrderItemsTable from '../../Pesan/Partials/OrderItemsTable.vue';
import OrderSummary from '../../Pesan/Partials/OrderSummary.vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    activeRoom: { type: Object, default: null },
    replyToId: { type: String, default: null },
    vouchers: { type: Array, default: () => [] },
    kurirRajaOngkir: { type: [Object, Array], default: () => ({}) },
    kurirLainnya: { type: [Object, Array], default: () => ({}) },
});

const emit = defineEmits(['close', 'submitted']);

const cartItems = ref([]);
const showOrderForm = ref(false);
const itemToEdit = ref(null);
const isSubmitting = ref(false);

const formState = ref({
    id_alamat: '',
    catatan_rekomendasi: '',
    kode_voucher: '',
    diskon_voucher_nominal: 0,
    ekspedisi_nama: 'Ambil di Toko',
    ekspedisi_layanan: 'Ambil Sendiri',
    harga_ongkir: 0,
});

const cartStorageKey = computed(() =>
    props.activeRoom?.id_room ? `livechat_rekomendasi_cart_${props.activeRoom.id_room}` : null
);

const activeCustomer = computed(() => props.activeRoom?.customer || null);

const activeCustomerName = computed(() => {
    const r = props.activeRoom;
    if (!r) return 'Customer';
    return r.customer?.user?.name || r.customer?.nama || r.id_customer || 'Customer';
});

const alamatOptions = computed(() => {
    const list = activeCustomer.value?.alamat || [];
    return list.map((a) => ({
        id_alamat: a.id_alamat,
        alamat_lengkap: `${a.label || 'Alamat'} - ${a.alamat_lengkap} (${a.kota})`,
    }));
});

const syncCustomerContext = () => {
    const cust = activeCustomer.value;
    localStorage.setItem('pos_active_customer', JSON.stringify(cust || null));
    if (!formState.value.id_alamat && alamatOptions.value.length > 0) {
        formState.value.id_alamat = alamatOptions.value[0].id_alamat;
    }
};

const loadCartForRoom = () => {
    if (!cartStorageKey.value) {
        cartItems.value = [];
        return;
    }
    try {
        cartItems.value = JSON.parse(localStorage.getItem(cartStorageKey.value)) || [];
    } catch {
        cartItems.value = [];
    }
};

watch(
    () => props.activeRoom?.id_room,
    () => {
        showOrderForm.value = false;
        itemToEdit.value = null;
        formState.value = {
            id_alamat: '',
            catatan_rekomendasi: '',
            kode_voucher: '',
            diskon_voucher_nominal: 0,
            ekspedisi_nama: 'Ambil di Toko',
            ekspedisi_layanan: 'Ambil Sendiri',
            harga_ongkir: 0,
        };
        loadCartForRoom();
        syncCustomerContext();
    },
    { immediate: true }
);

watch(
    () => props.show,
    (isOpen) => {
        if (isOpen) syncCustomerContext();
    }
);

watch(
    cartItems,
    (newCart) => {
        if (cartStorageKey.value) {
            localStorage.setItem(cartStorageKey.value, JSON.stringify(newCart));
        }
    },
    { deep: true }
);

onMounted(() => {
    syncCustomerContext();
});

const isCourierActive = (item) => {
    if (!item || typeof item !== 'object') return true;
    const raw = item.is_active ?? item.aktif ?? true;
    if (typeof raw === 'boolean') return raw;
    if (typeof raw === 'number') return raw === 1;
    if (typeof raw === 'string') return !['0', 'false', 'off', 'nonaktif'].includes(raw.toLowerCase());
    return true;
};

const ekspedisiOptions = computed(() => {
    const options = [
        { id: 'Ambil di Toko', nama: 'Ambil di Toko (Rp 0)' },
        { id: 'Kurir Toko', nama: 'Kurir Lokal / Instan' },
    ];
    const source = props.kurirRajaOngkir;
    if (source && typeof source === 'object') {
        const entries = Array.isArray(source) ? source.entries() : Object.entries(source);
        for (const [key, item] of entries) {
            if (!isCourierActive(item)) continue;
            const code = item?.code || item?.kode || String(key);
            const label = item?.nama || item?.nama_kurir || item?.label || code.toUpperCase();
            if (!options.some((o) => o.id === code)) {
                options.push({ id: code, nama: label });
            }
        }
    }
    return options;
});

const customLayananLokal = ref([]);
const manualLayananOptions = computed(() => {
    const options = [
        { id: 'Kurir Toko - Bayar Langsung', nama: 'Kurir Toko - Bayar Langsung' },
        { id: 'Kurir Toko - COD (Bayar di Tempat)', nama: 'Kurir Toko - COD (Bayar di Tempat)' },
    ];
    const source = props.kurirLainnya;
    if (source && typeof source === 'object') {
        const entries = Array.isArray(source) ? source.entries() : Object.entries(source);
        for (const [, item] of entries) {
            if (!isCourierActive(item)) continue;
            const nama = item?.nama || item?.nama_kurir || item?.label;
            if (nama) {
                options.push({ id: `${nama} - Bayar Langsung`, nama: `${nama} - Bayar Langsung` });
                options.push({ id: `${nama} - COD (Bayar di Tempat)`, nama: `${nama} - COD (Bayar di Tempat)` });
            }
        }
    }
    return [...options, ...customLayananLokal.value];
});

const handleCreateLayananLokal = (newValue) => {
    if (!newValue?.trim()) return;
    const exists = manualLayananOptions.value.some((o) => o.nama.toLowerCase() === newValue.toLowerCase());
    if (!exists) customLayananLokal.value.push({ id: newValue, nama: newValue });
    formState.value.ekspedisi_layanan = newValue;
};

const layananOptions = ref([]);
const isLoadingOngkir = ref(false);
const isManualEkspedisi = computed(() =>
    ['Ambil di Toko', 'Kurir Toko'].includes(formState.value.ekspedisi_nama)
);

const formatRupiah = (angka) =>
    new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(angka || 0);

const fetchOngkir = async () => {
    if (!formState.value.id_alamat || cartItems.value.length === 0 || isManualEkspedisi.value) return;
    isLoadingOngkir.value = true;
    layananOptions.value = [];
    formState.value.ekspedisi_layanan = '';
    formState.value.harga_ongkir = 0;

    try {
        const { data } = await axios.post('/ongkir/calculate', {
            id_alamat: formState.value.id_alamat,
            courier: formState.value.ekspedisi_nama,
            items: cartItems.value,
        });
        let costs = [];
        if (Array.isArray(data?.data)) {
            costs = data.data.map((i) => ({
                id: i.service,
                nama: `${i.service} (${i.etd || '-'} Hari) - ${formatRupiah(i.cost)}`,
                cost: i.cost,
            }));
        } else if (data?.rajaongkir?.results?.[0]?.costs) {
            costs = data.rajaongkir.results[0].costs.map((s) => ({
                id: s.service,
                nama: `${s.service} (${s.cost?.[0]?.etd || '-'} Hari) - ${formatRupiah(s.cost?.[0]?.value)}`,
                cost: s.cost?.[0]?.value || 0,
            }));
        }
        if (costs.length > 0) {
            layananOptions.value = costs;
            alertStore.show('Tarif Ongkir berhasil dihitung!', 'success');
        } else {
            alertStore.show('Layanan kurir tidak tersedia untuk rute tersebut.', 'error');
            formState.value.ekspedisi_nama = 'Kurir Toko';
        }
    } catch {
        alertStore.show('Gagal menghubungi server ongkir.', 'error');
        formState.value.ekspedisi_nama = 'Kurir Toko';
    } finally {
        isLoadingOngkir.value = false;
    }
};

watch(
    () => formState.value.ekspedisi_nama,
    async (newCourier) => {
        if (newCourier === 'Ambil di Toko') {
            layananOptions.value = [];
            formState.value.ekspedisi_layanan = 'Ambil Sendiri';
            formState.value.harga_ongkir = 0;
        } else if (newCourier === 'Kurir Toko') {
            layananOptions.value = [];
            formState.value.ekspedisi_layanan = '';
            formState.value.harga_ongkir = 0;
        } else {
            if (!formState.value.id_alamat) {
                alertStore.show('Pilih Alamat Tujuan terlebih dahulu!', 'warning');
                formState.value.ekspedisi_nama = 'Kurir Toko';
                return;
            }
            if (cartItems.value.length === 0) {
                alertStore.show('Keranjang masih kosong!', 'warning');
                formState.value.ekspedisi_nama = 'Kurir Toko';
                return;
            }
            await fetchOngkir();
        }
    }
);

watch(
    () => formState.value.ekspedisi_layanan,
    (newLayanan) => {
        if (!isManualEkspedisi.value && newLayanan) {
            const selected = layananOptions.value.find((l) => l.id === newLayanan);
            if (selected) formState.value.harga_ongkir = selected.cost;
        }
    }
);

const handleRequestAdd = () => {
    itemToEdit.value = null;
    showOrderForm.value = true;
};
const handleRequestEdit = (item) => {
    itemToEdit.value = { ...item };
    showOrderForm.value = true;
};
const handleCancelForm = () => {
    itemToEdit.value = null;
    showOrderForm.value = false;
};

const parseJsonSafe = (val, fallback) => {
    if (Array.isArray(val) || (typeof val === 'object' && val !== null)) return val;
    if (typeof val === 'string') {
        try { return JSON.parse(val); } catch { return fallback; }
    }
    return fallback;
};

const handleFormSubmit = (payload) => {
    const cartId = itemToEdit.value ? itemToEdit.value.cart_id : `cart_${Date.now()}`;
    const finishingArr = parseJsonSafe(payload.finishing, []);
    const rincianDiskonArr = parseJsonSafe(payload.rincian_diskon_snapshot, []);

    const dataToSave = {
        ...payload,
        cart_id: cartId,
        finishing: finishingArr,
        pesanan_item_finishing: finishingArr,
        rincian_diskon_snapshot: rincianDiskonArr,
        estimasi_pengerjaan_snapshot: payload.estimasi_pengerjaan,
    };

    if (dataToSave.file instanceof File) {
        dataToSave.file = { name: dataToSave.file.name, size: dataToSave.file.size, type: dataToSave.file.type };
    }

    if (itemToEdit.value) {
        const idx = cartItems.value.findIndex((c) => c.cart_id === itemToEdit.value.cart_id);
        if (idx !== -1) cartItems.value[idx] = dataToSave;
    } else {
        cartItems.value.push(dataToSave);
    }

    handleCancelForm();
    alertStore.show('Item tersimpan di keranjang!', 'success');
};

const hapusItem = (cartId) => {
    cartItems.value = cartItems.value.filter((c) => (c.id || c.cart_id) !== cartId);
    alertStore.show('Item dihapus', 'info');
};

const hitungTotalItem = (item) => {
    const qty = Number(item.jumlah) || 1;
    let hargaSatuProdukFull = Number(item.harga_satuan_snapshot) || 0;

    if (item.tipe_kalkulasi === 'cetak_buku') {
        let hal = parseInt(item.atribut_custom_snapshot?.['Jumlah Halaman'], 10);
        if (Number.isNaN(hal) || hal < 1) hal = 1;
        const namaSku = (item.nama_produk_snapshot || '').toLowerCase();
        const sisi = namaSku.includes('2 sisi') || namaSku.includes('dua sisi') || namaSku.includes('bolak') ? 2 : 1;
        hargaSatuProdukFull += Math.max(0, hal - 1) * sisi * 1500;
    } else if (item.tipe_kalkulasi === 'cetak_meteran') {
        let luas = parseFloat(item.atribut_custom_snapshot?.['Luas Dihargai (m2)']) || 1;
        if (luas < 1) luas = 1;
        hargaSatuProdukFull *= luas;
    }

    const totalProdukItem = hargaSatuProdukFull * qty;
    const finishings = parseJsonSafe(item.pesanan_item_finishing || item.finishing, []);
    let totalFinishing = 0;

    finishings.forEach((f) => {
        const biaya = f.tipe === 'persen'
            ? hargaSatuProdukFull * (Number(f.harga_finishing_snapshot) / 100)
            : Number(f.harga_finishing_snapshot) || 0;
        totalFinishing += f.kali_jumlah_pesan ? biaya * qty : biaya;
    });

    const slaTotal = Number(item.harga_pengerjaan_snapshot) || 0;
    return totalProdukItem + totalFinishing + slaTotal;
};

const totalProduk = computed(() => cartItems.value.reduce((sum, item) => sum + hitungTotalItem(item), 0));

const voucherOptions = computed(() => {
    const roleId = String(activeCustomer.value?.id_role_customer || '');
    return (props.vouchers || [])
        .filter((v) => {
            const isActive = v.is_active && new Date(v.berlaku_sampai) > new Date();
            const hasQuota = v.kuota_penggunaan === null || v.kuota_penggunaan > 0;
            const isRoleValid = !v.role_customer_targets || v.role_customer_targets.length === 0 || v.role_customer_targets.includes(roleId);
            return isActive && hasQuota && isRoleValid;
        })
        .map((v) => ({ value: v.kode_voucher, label: `${v.kode_voucher} - Diskon ${v.persentase_diskon}%` }));
});

watch(
    [() => formState.value.kode_voucher, cartItems],
    ([newKode, newItems]) => {
        if (!newKode) {
            formState.value.diskon_voucher_nominal = 0;
            return;
        }
        const voucher = props.vouchers?.find((v) => v.kode_voucher === newKode);
        if (!voucher) {
            formState.value.diskon_voucher_nominal = 0;
            return;
        }
        let subtotalTarget = 0;
        if (voucher.tipe_target === 'semua_pesanan') {
            subtotalTarget = newItems.reduce((sum, i) => sum + hitungTotalItem(i), 0);
        } else if (voucher.tipe_target === 'produk_tertentu') {
            subtotalTarget = newItems
                .filter((i) => i.id_sku.split('-SKU-')[0] === voucher.id_produk_target)
                .reduce((sum, i) => sum + hitungTotalItem(i), 0);
        } else if (voucher.tipe_target === 'sku_tertentu') {
            subtotalTarget = newItems
                .filter((i) => i.id_sku === voucher.id_sku_target)
                .reduce((sum, i) => sum + hitungTotalItem(i), 0);
        }
        if (subtotalTarget < Number(voucher.minimal_transaksi_rupiah || 0)) {
            formState.value.diskon_voucher_nominal = 0;
            return;
        }
        const kalkulasi = (subtotalTarget * Number(voucher.persentase_diskon || 0)) / 100;
        const maks = Number(voucher.maksimal_potongan_rupiah || 0);
        formState.value.diskon_voucher_nominal = Math.round(maks > 0 && kalkulasi > maks ? maks : kalkulasi);
    },
    { deep: true }
);

const ongkirEfektif = computed(() =>
    formState.value.ekspedisi_nama === 'Ambil di Toko' ? 0 : Number(formState.value.harga_ongkir) || 0
);

const grandTotal = computed(() =>
    Math.max(0, totalProduk.value + ongkirEfektif.value - (Number(formState.value.diskon_voucher_nominal) || 0))
);

const submitRekomendasi = () => {
    if (!props.activeRoom) return;
    if (cartItems.value.length === 0) {
        alertStore.show('Keranjang masih kosong!', 'error');
        return;
    }

    const namaEkspedisiAsli =
        ekspedisiOptions.value.find((e) => e.id === formState.value.ekspedisi_nama)?.nama ||
        formState.value.ekspedisi_nama;

    const itemsPayload = cartItems.value.map((item) => {
        const finishingArr = parseJsonSafe(item.pesanan_item_finishing || item.finishing, []);
        const rincianDiskonArr = parseJsonSafe(item.rincian_diskon_snapshot, []);

        let fileDesain = item.file_desain || null;
        if (!fileDesain && item.tipe_file) {
            fileDesain = {
                tipe: item.tipe_file,
                nilai: item.tipe_file === 'link' ? item.link_file : item.file?.name || null,
            };
        }

        return {
            id_sku: item.id_sku,
            nama_produk_snapshot: item.nama_produk_snapshot,
            jumlah: Number(item.jumlah) || 1,
            atribut_custom_snapshot: item.atribut_custom_snapshot || null,
            harga_dasar_awal_snapshot: Number(item.harga_dasar_awal_snapshot) || Number(item.harga_satuan_snapshot) || 0,
            total_diskon_snapshot: Number(item.total_diskon_snapshot) || 0,
            rincian_diskon_snapshot: rincianDiskonArr,
            harga_satuan_snapshot: Number(item.harga_satuan_snapshot) || 0,
            estimasi_pengerjaan_snapshot: item.estimasi_pengerjaan_snapshot || item.estimasi_pengerjaan || 'Reguler',
            harga_pengerjaan_snapshot: Number(item.harga_pengerjaan_snapshot) || 0,
            total_berat_snapshot: Number(item.total_berat_snapshot) || 0,
            file_desain: fileDesain,
            catatan: item.catatan || null,
            finishing: finishingArr,
        };
    });

    isSubmitting.value = true;
    router.post(
        route('livechat.rekomendasi.store', props.activeRoom.id_room),
        {
            balas_ke_id_pesan_chat: props.replyToId || null,
            id_alamat: formState.value.id_alamat || 'Alamat Toko',
            catatan_rekomendasi: formState.value.catatan_rekomendasi || null,
            kode_voucher: formState.value.kode_voucher || null,
            diskon_voucher_nominal: Number(formState.value.diskon_voucher_nominal) || 0,
            ekspedisi_nama: isManualEkspedisi.value ? formState.value.ekspedisi_nama : namaEkspedisiAsli.toUpperCase(),
            ekspedisi_layanan: formState.value.ekspedisi_nama === 'Ambil di Toko' ? 'Ambil Sendiri' : formState.value.ekspedisi_layanan || null,
            harga_ongkir: ongkirEfektif.value,
            items: itemsPayload,
        },
        {
            preserveScroll: true,
            onSuccess: () => {
                cartItems.value = [];
                if (cartStorageKey.value) localStorage.removeItem(cartStorageKey.value);
                showOrderForm.value = false;
                itemToEdit.value = null;
                formState.value.catatan_rekomendasi = '';
                formState.value.kode_voucher = '';
                formState.value.diskon_voucher_nominal = 0;
                emit('submitted');
                emit('close');
                alertStore.show('Rekomendasi produk terkirim ke chat!', 'success');
            },
            onError: (errs) => {
                console.error('Error rekomendasi:', errs);
                const firstErr = errs?.rekomendasi || Object.values(errs || {})[0];
                alertStore.show(firstErr || 'Gagal mengirim rekomendasi!', 'error');
            },
            onFinish: () => {
                isSubmitting.value = false;
            },
        }
    );
};
</script>

<template>
    <div v-if="show && activeRoom" class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-5 bg-black/50 backdrop-blur-[1px]">
        <div class="w-full max-w-6xl p-4 sm:p-6 space-y-5 border shadow-2xl rounded-3xl bg-base-100 border-base-300 max-h-[92vh] overflow-y-auto">
            <div class="flex items-center justify-between gap-3 pb-3 border-b border-base-200">
                <div>
                    <h3 class="text-lg font-black text-base-content">Rekomendasi Produk — {{ activeCustomerName }}</h3>
                    <p class="text-xs text-base-content/60">Alur pemilihan produk disamakan dengan POS Kasir.</p>
                </div>
                <button type="button" class="btn btn-sm btn-circle btn-ghost" @click="emit('close')">
                    <X class="w-4 h-4" />
                </button>
            </div>

            <div class="grid items-start grid-cols-1 gap-6 lg:grid-cols-12">
                <div class="space-y-5 lg:col-span-8">
                    <div class="p-5 border shadow-sm bg-base-100 border-base-200/80 rounded-3xl">
                        <div class="grid grid-cols-1 gap-4 md:grid-cols-12">
                            <div class="md:col-span-12">
                                <CustomSelect
                                    v-model="formState.id_alamat"
                                    label="Alamat Tujuan"
                                    :options="alamatOptions"
                                    valueKey="id_alamat"
                                    labelKey="alamat_lengkap"
                                    placeholder="-- Alamat Toko / Walk-in --"
                                    :disabled="alamatOptions.length === 0"
                                />
                            </div>
                            <div class="md:col-span-4">
                                <CustomSelect v-model="formState.ekspedisi_nama" label="Kurir / Ekspedisi" :options="ekspedisiOptions" valueKey="id" labelKey="nama" />
                            </div>
                            <div class="md:col-span-4" v-if="formState.ekspedisi_nama !== 'Ambil di Toko'">
                                <CustomSelectSearch
                                    v-if="isManualEkspedisi"
                                    v-model="formState.ekspedisi_layanan"
                                    label="Layanan Lokal"
                                    :options="manualLayananOptions"
                                    valueKey="id"
                                    labelKey="nama"
                                    placeholder="Pilih Instan/Lokal..."
                                    :addOption="true"
                                    @onCreate="handleCreateLayananLokal"
                                />
                                <template v-else>
                                    <div v-if="isLoadingOngkir" class="flex flex-col gap-1">
                                        <label class="block ml-1 text-[10px] font-bold uppercase opacity-70">Layanan Ongkir</label>
                                        <div class="flex items-center gap-2 px-3 text-xs font-bold border h-11 border-base-300 bg-base-200/50 rounded-xl text-primary animate-pulse">
                                            <span class="loading loading-spinner loading-xs"></span> Mengambil Tarif...
                                        </div>
                                    </div>
                                    <CustomSelect v-else v-model="formState.ekspedisi_layanan" label="Layanan Ongkir" :options="layananOptions" valueKey="id" labelKey="nama" placeholder="Pilih Layanan Ekspedisi..." />
                                </template>
                            </div>
                            <div class="md:col-span-4" v-if="formState.ekspedisi_nama !== 'Ambil di Toko'">
                                <CustomInputNumber v-model="formState.harga_ongkir" label="Biaya Ongkir (Rp)" placeholder="Rp 0" :readonly="!isManualEkspedisi" />
                            </div>
                        </div>
                    </div>

                    <div v-show="showOrderForm" class="transition-all duration-300">
                        <OrderFormCard v-if="showOrderForm" :isPosMode="true" :editData="itemToEdit" @cancel="handleCancelForm" @submit="handleFormSubmit" />
                    </div>

                    <OrderItemsTable :items="cartItems" @requestEdit="handleRequestEdit" @deleteItem="hapusItem" @addItem="handleRequestAdd" />

                    <div class="p-5 space-y-4 border shadow-sm bg-base-100 border-base-200/80 rounded-3xl">
                        <CustomSelectSearch v-model="formState.kode_voucher" :options="voucherOptions" labelKey="label" valueKey="value" label="KODE VOUCHER PROMO" placeholder="Cari Voucher Tersedia..." :addOption="false" />
                        <CustomTextarea v-model="formState.catatan_rekomendasi" label="Catatan Rekomendasi" :rows="3" placeholder="Catatan tambahan untuk customer..." />
                    </div>
                </div>

                <div class="space-y-4 lg:col-span-4 lg:sticky lg:top-2">
                    <OrderSummary
                        :total_tagihan="totalProduk"
                        :harga_ongkir="ongkirEfektif"
                        :diskon_voucher_nominal="formState.diskon_voucher_nominal"
                        :kode_voucher="formState.kode_voucher"
                        :kode_unik="0"
                        :total_transfer="grandTotal"
                        :total_dibayar="0"
                        :sisa_tagihan="grandTotal"
                    />
                    <div class="flex gap-2">
                        <CustomButton type="button" variant="secondary" class="w-1/3" @click="emit('close')">Batal</CustomButton>
                        <CustomButton type="button" variant="primary" class="w-2/3" :disabled="isSubmitting || cartItems.length === 0" @click="submitRekomendasi">
                            <span v-if="isSubmitting" class="loading loading-spinner loading-xs"></span>
                            <span v-else>Kirim ke Chat</span>
                        </CustomButton>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
