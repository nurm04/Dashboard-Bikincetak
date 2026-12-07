<script setup>
import { ref, computed, watch } from 'vue';
import { Head, usePage, router } from '@inertiajs/vue3';
import StafLayout from '@/Layouts/StafLayout.vue';
import CustomButton from '@/Components/Form/CustomButton.vue';
import CustomInputSearch from '@/Components/Form/CustomInputSearch.vue';

// Import Komponen Tab
import TabMenungguAlokasi from './Partials/TabMenungguAlokasi.vue';
import TabPengerjaan from './Partials/TabPengerjaan.vue';
import TabPengantaran from './Partials/TabPengantaran.vue';

const page = usePage();
const currentUser = page.props.auth?.user;
const isVendor = computed(() => currentUser?.role === 'vendor');

const props = defineProps({
    pesananProduksi: Array,
    vendors: Array,
    stafs: Array,
    currentVendorId: String,
    kurirRajaOngkir: { type: Object, default: () => ({}) },
    kurirLainnya: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
});

const debounce = (fn, delay) => {
    let timeoutId;
    return (...args) => {
        clearTimeout(timeoutId);
        timeoutId = setTimeout(() => fn(...args), delay);
    };
};

const search = ref(props.filters?.search || '');

watch(
    search,
    debounce((newSearch) => {
        router.get(route('produksi.index'), {
            search: newSearch,
        }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, 300)
);

const activeTab = ref(isVendor.value ? 'desain' : 'alokasi');

const isVendorSchedule = (prod) => {
    if (!isVendor.value) return true;
    return prod?.tipe_pengerjaan === 'vendor' && String(prod?.id_vendor) === String(props.currentVendorId);
};

// Bentuk ulang pesanan khusus vendor agar hanya memuat item & jadwal tugas vendor tersebut
const scopedPesananProduksi = computed(() => {
    const rawList = props.pesananProduksi || [];
    if (!isVendor.value) return rawList;

    return rawList
        .map(pesanan => {
            const scopedItems = (pesanan.pesanan_item || [])
                .map(item => {
                    const vendorSchedules = (item.pesanan_item_produksi || []).filter(isVendorSchedule);
                    if (vendorSchedules.length === 0) return null;
                    return {
                        ...item,
                        pesanan_item_produksi: vendorSchedules,
                    };
                })
                .filter(Boolean);

            if (scopedItems.length === 0) return null;

            return {
                ...pesanan,
                pesanan_item: scopedItems,
            };
        })
        .filter(Boolean);
});

// Cek apakah pesanan masih memiliki jadwal kategori 'desain' yang belum selesai
const hasPendingDesain = (pesanan) => {
    if (!pesanan?.pesanan_item) return false;
    return pesanan.pesanan_item.some(item =>
        item.pesanan_item_produksi?.some(prod =>
            isVendorSchedule(prod) &&
            !isRejectedOrUnallocatedSchedule(prod) &&
            prod.kategori_produksi?.toLowerCase() === 'desain' &&
            prod.status_pengerjaan !== 'selesai'
        )
    );
};

const hasWaitingVendorSchedule = (pesanan) => {
    return pesanan?.pesanan_item?.some(item =>
        item.pesanan_item_produksi?.some(prod =>
            isVendorSchedule(prod) &&
            !isRejectedOrUnallocatedSchedule(prod) &&
            prod.status_pengerjaan === 'menunggu'
        )
    );
};

// Logic untuk mengecek apakah semua item/tugas yang tampil sudah selesai
const isReadyToShip = (pesanan) => {
    if (!pesanan.pesanan_item || pesanan.pesanan_item.length === 0) return false;
    let hasSchedule = false;
    let allCompleted = true;

    pesanan.pesanan_item.forEach(item => {
        const schedules = (item.pesanan_item_produksi || []).filter(isVendorSchedule);
        if (schedules.length === 0) {
            allCompleted = false;
        } else {
            hasSchedule = true;
            schedules.forEach(sch => {
                if (sch.status_pengerjaan !== 'selesai') allCompleted = false;
            });
        }
    });

    return hasSchedule && allCompleted;
};

// Jadwal yang dikembalikan ke Tab Alokasi (ditolak vendor atau vendornya kosong)
const isRejectedOrUnallocatedSchedule = (prod) => {
    if (!prod || prod.status_pengerjaan !== 'menunggu') return false;
    return (
        (typeof prod.deskripsi_pengerjaan === 'string' && prod.deskripsi_pengerjaan.startsWith('[DITOLAK VENDOR')) ||
        (prod.tipe_pengerjaan === 'vendor' && !prod.id_vendor)
    );
};

// Cek apakah ada jadwal yang perlu dialokasikan ulang oleh Staf
const hasRejectedVendorSchedule = (pesanan) => {
    return pesanan?.pesanan_item?.some(item =>
        item.pesanan_item_produksi?.some(prod => isRejectedOrUnallocatedSchedule(prod))
    );
};

// Cek apakah pesanan punya jadwal yang tidak ditolak (masih aktif di Tab Desain/Produksi)
const hasNonRejectedSchedule = (pesanan) => {
    return pesanan?.pesanan_item?.some(item =>
        item.pesanan_item_produksi?.some(prod =>
            isVendorSchedule(prod) && !isRejectedOrUnallocatedSchedule(prod)
        )
    );
};

// Tab Alokasi: pesanan menunggu_diproses atau punya jadwal yang ditolak vendor
const listAlokasi = computed(() =>
    scopedPesananProduksi.value.filter(p => {
        if (isVendor.value) {
            return p.status_operasional === 'menunggu_diproses';
        }
        return p.status_operasional === 'menunggu_diproses' || hasRejectedVendorSchedule(p);
    })
);

const listSedangDikerjakan = computed(() =>
    scopedPesananProduksi.value.filter(p => {
        if (p.status_operasional !== 'proses_pengerjaan' || isReadyToShip(p)) return false;
        if (isVendor.value) {
            return p.pesanan_item?.some(item =>
                item.pesanan_item_produksi?.some(prod =>
                    isVendorSchedule(prod) && !isRejectedOrUnallocatedSchedule(prod)
                )
            );
        }
        return hasNonRejectedSchedule(p);
    })
);

// Tab Desain: pesanan yang punya jadwal kategori 'desain' dan belum selesai
const listDesain = computed(() =>
    listSedangDikerjakan.value.filter(p => hasPendingDesain(p))
);

// Tab Produksi: semua pesanan proses_pengerjaan (belum siap kirim)
const listProduksi = computed(() => {
    if (!isVendor.value) {
        return listSedangDikerjakan.value;
    }

    return scopedPesananProduksi.value.filter(pesanan =>
        pesanan.status_operasional === 'proses_pengerjaan' &&
        !isReadyToShip(pesanan) &&
        pesanan.pesanan_item?.some(item =>
            item.pesanan_item_produksi?.some(prod =>
                isVendorSchedule(prod) &&
                prod.kategori_produksi?.toLowerCase() !== 'desain'
            )
        )
    );
});

// Tab Pengantaran: Status proses_pengerjaan DAN SUDAH siap kirim (Semua item selesai)
const listPengantaran = computed(() =>
    scopedPesananProduksi.value.filter(p => p.status_operasional === 'proses_pengerjaan' && isReadyToShip(p))
);
</script>

<template>
    <Head title="Dashboard Produksi" />
    <StafLayout>
        <template #header>
            <div class="flex flex-col justify-between w-full gap-4 md:flex-row md:items-center">
                <div>
                    <h2 class="text-xl font-semibold leading-tight text-base-content">
                        Produksi & Alokasi
                    </h2>
                    <p class="mt-1 text-sm text-base-content/60">Pantau antrean, pecah tugas ke vendor, dan perbarui progres.</p>
                </div>

                <CustomButton type="link" :href="route('produksi.histori')" class="w-full md:w-auto shrink-0" block>
                    <template #icon>
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </template>
                    Histori Produksi
                </CustomButton>
            </div>
        </template>

        <div class="px-4 py-8 mx-auto space-y-6 max-w-7xl sm:px-6 lg:px-8">

            <!-- FITUR PENCARIAN -->
            <div v-if="!isVendor" class="flex items-center justify-start w-full mb-2">
                <CustomInputSearch
                    v-model="search"
                    class="w-full sm:w-80"
                    placeholder="Cari ID / Nama / Produk..."
                />
            </div>

            <!-- TAB BAR -->
            <div class="flex gap-4 pb-px mb-2 overflow-x-auto border-b flex-nowrap border-base-300 sm:gap-6 custom-scrollbar">
                <button
                    v-if="!isVendor"
                    @click="activeTab = 'alokasi'"
                    :class="[
                        'pb-3 text-sm font-bold tracking-wide transition-colors border-b-2 whitespace-nowrap px-4 sm:px-0 shrink-0',
                        activeTab === 'alokasi'
                            ? 'text-primary border-primary'
                            : 'text-base-content/50 border-transparent hover:text-base-content/80'
                    ]"
                >
                    Menunggu Alokasi
                    <span v-if="listAlokasi.length > 0" class="px-2 py-0.5 ml-1.5 text-xs text-white bg-error rounded-full">
                        {{ listAlokasi.length }}
                    </span>
                </button>

                <button
                    @click="activeTab = 'desain'"
                    :class="[
                        'pb-3 text-sm font-bold tracking-wide transition-colors border-b-2 whitespace-nowrap px-4 sm:px-0 shrink-0',
                        activeTab === 'desain'
                            ? 'text-primary border-primary'
                            : 'text-base-content/50 border-transparent hover:text-base-content/80'
                    ]"
                >
                    Desain
                    <span v-if="listDesain.length > 0" class="px-2 py-0.5 ml-1.5 text-xs text-white bg-error rounded-full">
                        {{ listDesain.length }}
                    </span>
                </button>

                <button
                    @click="activeTab = 'produksi'"
                    :class="[
                        'pb-3 text-sm font-bold tracking-wide transition-colors border-b-2 whitespace-nowrap px-4 sm:px-0 shrink-0',
                        activeTab === 'produksi'
                            ? 'text-primary border-primary'
                            : 'text-base-content/50 border-transparent hover:text-base-content/80'
                    ]"
                >
                    Produksi
                    <span v-if="listProduksi.length > 0" class="px-2 py-0.5 ml-1.5 text-xs text-white bg-error rounded-full">
                        {{ listProduksi.length }}
                    </span>
                </button>

                <button
                    v-if="!isVendor"
                    @click="activeTab = 'pengantaran'"
                    :class="[
                        'pb-3 text-sm font-bold tracking-wide transition-colors border-b-2 whitespace-nowrap px-4 sm:px-0 shrink-0',
                        activeTab === 'pengantaran'
                            ? 'text-primary border-primary'
                            : 'text-base-content/50 border-transparent hover:text-base-content/80'
                    ]"
                >
                    Pengantaran
                    <span v-if="listPengantaran.length > 0" class="px-2 py-0.5 ml-1.5 text-xs text-white bg-error rounded-full">
                        {{ listPengantaran.length }}
                    </span>
                </button>
            </div>

            <!-- TAB CONTENT -->
            <div class="mt-4">
                <TabMenungguAlokasi
                    v-if="!isVendor && activeTab === 'alokasi'"
                    :pesananList="listAlokasi"
                    :vendors="vendors"
                    :stafs="stafs"
                    :currentUser="currentUser"
                />

                <TabPengerjaan
                    v-if="activeTab === 'desain'"
                    mode="desain"
                    :pesananList="listDesain"
                    :vendors="vendors"
                    :stafs="stafs"
                    :currentUser="currentUser"
                    :currentVendorId="currentVendorId"
                />

                <TabPengerjaan
                    v-if="activeTab === 'produksi'"
                    mode="produksi"
                    :pesananList="listProduksi"
                    :vendors="vendors"
                    :stafs="stafs"
                    :currentUser="currentUser"
                    :currentVendorId="currentVendorId"
                />

                <TabPengantaran
                    v-if="!isVendor && activeTab === 'pengantaran'"
                    :pesananList="listPengantaran"
                    :currentUser="currentUser"
                    :kurirRajaOngkir="kurirRajaOngkir"
                    :kurirLainnya="kurirLainnya"
                />
            </div>

        </div>
    </StafLayout>
</template>

<style scoped>
.custom-scrollbar::-webkit-scrollbar {
    display: none;
}
.custom-scrollbar {
    -ms-overflow-style: none;
    scrollbar-width: none;
}
</style>
