<script setup>
import Sidebar from '@/Components/Sidebar.vue';
import NavBottom from '@/Components/NavBottom.vue';
import ThemeSwitcher from '@/Components/ThemeSwitcher.vue';
import Dropdown from '@/Components/Dropdown.vue';
import CustomAlert from '@/Components/CustomAlert.vue';
import { usePage, Link, router } from '@inertiajs/vue3';
import { watch, onMounted, ref, computed, onUnmounted } from 'vue';
import { alertStore } from '@/Utils/alertStore';
import CustomInputSearch from '@/Components/Form/CustomInputSearch.vue';
import { requestFirebaseNotificationPermission, onMessageListener } from '@/firebase.js';

const page = usePage();

const isVendor = computed(() => page.props.auth?.user?.role === 'vendor');
const stafRole = computed(() => page.props.auth?.user?.staf?.id_role_staf);
const isLiveChatPage = computed(() => {
    const path = window.location.pathname || page.url || '';
    return path.startsWith('/live-chat');
});

watch(() => page.props.flash, (flash) => {
    if (flash?.success) alertStore.show(flash.success, 'success');
    if (flash?.error) alertStore.show(flash.error, 'error');
}, { deep: true });

const notifikasiBanyak = ref([]);
const liveChatUnreadCount = ref(
    Number(
        page.props.liveChatUnreadCount ??
        page.props.live_chat_unread_count ??
        page.props.auth?.unread_live_chat_count ??
        0
    ) || 0
);
let liveChatPollInterval = null;
let removeInertiaSuccessListener = null;

const formattedLiveChatBadge = computed(() => {
    if (liveChatUnreadCount.value <= 0) return '';
    return liveChatUnreadCount.value > 99 ? '99+' : String(liveChatUnreadCount.value);
});

const liveChatHref = computed(() => {
    try {
        if (typeof route === 'function') {
            return route('livechat.rooms.index');
        }
    } catch {
        // fallback ke path statis
    }
    return '/live-chat';
});

const syncUnreadFromPage = () => {
    const raw =
        page.props.liveChatUnreadCount ??
        page.props.live_chat_unread_count ??
        page.props.auth?.unread_live_chat_count;

    if (raw !== undefined && raw !== null) {
        const next = Number(raw);
        if (!Number.isNaN(next)) {
            liveChatUnreadCount.value = Math.max(0, next);
        }
    }
};

const fetchLiveChatUnreadCount = async () => {
    if (isVendor.value || document.hidden || !navigator.onLine) return;

    try {
        const res = await fetch('/api/live-chat/unread-count', {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'include',
        });
        if (!res.ok) return;

        const contentType = res.headers.get('content-type') || '';
        if (!contentType.includes('application/json')) return;

        const data = await res.json();
        const count =
            data?.unread_count ??
            data?.count ??
            data?.data?.unread_count ??
            data?.data?.count;

        if (typeof count === 'number' && !Number.isNaN(count)) {
            liveChatUnreadCount.value = Math.max(0, count);
        }
    } catch {
        // abaikan error jaringan sesaat
    }
};

const handleExternalUnreadUpdate = (e) => {
    const detail = e?.detail;
    if (typeof detail?.count === 'number' && !Number.isNaN(detail.count)) {
        liveChatUnreadCount.value = Math.max(0, detail.count);
    } else if (typeof detail?.delta === 'number' && !Number.isNaN(detail.delta)) {
        liveChatUnreadCount.value = Math.max(0, liveChatUnreadCount.value + detail.delta);
    }
};

const handleExternalUnreadRefresh = () => {
    syncUnreadFromPage();
    void fetchLiveChatUnreadCount();
};

watch(
    () => [
        page.props.liveChatUnreadCount,
        page.props.live_chat_unread_count,
        page.props.auth?.unread_live_chat_count,
    ],
    () => {
        syncUnreadFromPage();
    }
);

const soundKasir = new Audio('/sounds/notif kasir.mp3');
const soundProduksi = new Audio('/sounds/notif produksi.mp3');

let originalTitle = '';

const isSidebarCollapsed = ref(localStorage.getItem('sidebar_collapsed') === 'true');
const isMobileSidebarOpen = ref(false);
const isMobileSearchOpen = ref(false);

const isKeyboardOpen = ref(false);
let keyboardTimeout = null;

const toggleSidebar = () => {
    isSidebarCollapsed.value = !isSidebarCollapsed.value;
    localStorage.setItem('sidebar_collapsed', isSidebarCollapsed.value);
};

const playNotificationSound = (tipe) => {
    const soundToPlay = tipe === 'pesanan' ? soundKasir : soundProduksi;

    soundToPlay.currentTime = 0;
    soundToPlay.play().catch(err => {
        console.warn('Suara ke-blokir, user belum berinteraksi dengan halaman.', err);
    });
};

const tambahNotifKeLayar = (kodePesanan, judul, pesan, tipe) => {
    if (stafRole.value !== 'ROLE-STAF-ADMIN') {
        playNotificationSound(tipe);
    }

    if (document.hidden) {
        document.title = `(1) 🔔 ${judul}`;
    }

    const idNotif = Date.now();
    notifikasiBanyak.value.push({
        id: idNotif,
        tipe: tipe,
        judul: judul,
        pesan: `${pesan}: ${kodePesanan}`,
    });

    setTimeout(() => {
        notifikasiBanyak.value = notifikasiBanyak.value.filter(n => n.id !== idNotif);
    }, 5000);

    router.reload({ preserveScroll: true, preserveState: true });
};

const handleFocusIn = (e) => {
    if (window.innerWidth >= 1024) return;

    const target = e.target;
    if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT')) {
        const ignoreTypes = ['checkbox', 'radio', 'button', 'submit', 'file', 'color', 'hidden', 'range'];
        if (!ignoreTypes.includes(target.type)) {
            if (keyboardTimeout) clearTimeout(keyboardTimeout);
            isKeyboardOpen.value = true;
        }
    }
};

const handleFocusOut = () => {
    keyboardTimeout = setTimeout(() => {
        isKeyboardOpen.value = false;
    }, 300);
};

onMounted(() => {
    originalTitle = document.title;

    if (page.props.flash?.success) alertStore.show(page.props.flash.success, 'success');

    window.addEventListener('focus', () => {
        document.title = originalTitle;
        void fetchLiveChatUnreadCount();
    });

    window.addEventListener('focusin', handleFocusIn);
    window.addEventListener('focusout', handleFocusOut);
    window.addEventListener('livechat:unread-updated', handleExternalUnreadUpdate);
    window.addEventListener('livechat:unread-refresh', handleExternalUnreadRefresh);

    removeInertiaSuccessListener = router.on('success', () => {
        syncUnreadFromPage();
    });

    void fetchLiveChatUnreadCount();
    liveChatPollInterval = setInterval(() => {
        void fetchLiveChatUnreadCount();
    }, 15000);

    requestFirebaseNotificationPermission();

    const listenToFCM = async () => {
        try {
            while (true) {
                const payload = await onMessageListener();

                const judul = payload.notification?.title || 'Notifikasi Baru';
                const pesan = payload.notification?.body || '';

                const tipe = payload.data?.tipe || 'pesanan';
                const kode = payload.data?.kode || '';

                if ((tipe === 'live_chat' || payload.data?.room_id) && !window.location.pathname.startsWith('/live-chat')) {
                    liveChatUnreadCount.value += 1;
                }

                tambahNotifKeLayar(kode, judul, pesan, tipe);
            }
        } catch (err) {
            console.log('FCM Listener error: ', err);
        }
    };
    listenToFCM();

    if (window.Echo) {
        window.Echo.leave('pesanan-channel');
        window.Echo.leave('produksi-channel');
        window.Echo.leave('live-chat-channel');

        if (!isVendor.value) {
            if (['ROLE-STAF-ADMIN', 'ROLE-STAF-KASIR'].includes(stafRole.value)) {
                window.Echo.channel('pesanan-channel')
                    .listen('.pesanan.baru', (e) => {
                        const kodePesanan = e?.pesan?.id_pesan || e?.pesanan?.id_pesan || 'Cek Dashboard';
                        tambahNotifKeLayar(kodePesanan, 'Pesanan Baru!', 'Ada order masuk baru', 'pesanan');
                    });
            }

            if (['ROLE-STAF-ADMIN', 'ROLE-STAF-PRODUKSI'].includes(stafRole.value)) {
                window.Echo.channel('produksi-channel')
                    .listen('.produksi.baru', (e) => {
                        const kodePesanan = e?.pesan?.id_pesan || e?.pesanan?.id_pesan || 'Cek Dashboard';
                        tambahNotifKeLayar(kodePesanan, 'Antrean Produksi!', 'Pesanan Lunas/DP, siap dikerjakan', 'produksi');
                    });
            }

            window.Echo.channel('live-chat-channel')
                .listen('.pesan.baru', (e) => {
                    window.dispatchEvent(new CustomEvent('livechat:pesan-baru', { detail: e }));

                    if (!window.location.pathname.startsWith('/live-chat')) {
                        liveChatUnreadCount.value += 1;
                    }
                })
                .listen('.pesan.dibaca', (e) => {
                    window.dispatchEvent(new CustomEvent('livechat:pesan-dibaca', { detail: e }));
                    void fetchLiveChatUnreadCount();
                });
        }
    } else {
        console.error("Waduh, window.Echo belum aktif! Cek file bootstrap.js lu.");
    }
});

onUnmounted(() => {
    if (window.Echo) {
        window.Echo.leave('pesanan-channel');
        window.Echo.leave('produksi-channel');
        window.Echo.leave('live-chat-channel');
    }
    if (liveChatPollInterval) clearInterval(liveChatPollInterval);
    if (keyboardTimeout) clearTimeout(keyboardTimeout);
    window.removeEventListener('focusin', handleFocusIn);
    window.removeEventListener('focusout', handleFocusOut);
    window.removeEventListener('livechat:unread-updated', handleExternalUnreadUpdate);
    window.removeEventListener('livechat:unread-refresh', handleExternalUnreadRefresh);
    removeInertiaSuccessListener?.();
});

const globalSearchKey = ref(new URLSearchParams(window.location.search).get('key') || '');

const doGlobalSearch = () => {
    if (!globalSearchKey.value.trim()) return;
    router.get('/search', { key: globalSearchKey.value });
    isMobileSearchOpen.value = false;
};
</script>

<template>
    <div class="relative flex w-full min-h-screen overflow-x-hidden bg-base-200 text-base-content selection:bg-primary selection:text-white">

        <Sidebar
            v-if="!isVendor"
            :isCollapsed="isSidebarCollapsed"
            :isMobileOpen="isMobileSidebarOpen"
            @closeMobile="isMobileSidebarOpen = false"
        />

        <div :class="{ 'hidden': isKeyboardOpen || isLiveChatPage }">
            <NavBottom v-if="!isVendor" />
        </div>

        <div class="flex flex-col flex-1 min-w-0 min-h-screen transition-all duration-300" :class="!isVendor ? (isSidebarCollapsed ? 'lg:ml-20' : 'lg:ml-64') : ''">

            <!-- NAVBAR UTAMA -->
            <nav
                class="fixed top-0 right-0 z-30 flex items-center h-16 px-4 transition-all duration-300 border-b shadow-sm lg:px-8 bg-base-100/90 backdrop-blur-md border-base-300"
                :class="!isVendor ? (isSidebarCollapsed ? 'left-0 lg:left-20' : 'left-0 lg:left-64') : 'left-0'"
            >
                <div class="flex items-center gap-3">
                    <button v-if="!isVendor" @click="toggleSidebar" class="hidden lg:flex btn btn-ghost btn-sm btn-circle hover:bg-base-200 ring-1 ring-base-300/50">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="w-5 h-5">
                            <path v-if="!isSidebarCollapsed" stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                            <path v-else stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5M12 17.25h8.25" />
                        </svg>
                    </button>

                    <button v-if="!isVendor" @click="isMobileSidebarOpen = true" class="flex lg:hidden btn btn-ghost btn-sm btn-circle hover:bg-base-200 ring-1 ring-base-300/50">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="w-5 h-5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                        </svg>
                    </button>

                    <div v-else class="flex items-center ml-1">
                        <span class="text-xl italic font-black tracking-tighter text-primary drop-shadow-sm">
                            BIKIN<span class="text-base-content">CETAK</span>
                        </span>
                    </div>

                    <div v-if="!isVendor" class="flex-1 hidden max-w-md ml-2 md:block">
                        <form @submit.prevent="doGlobalSearch">
                            <CustomInputSearch
                                v-model="globalSearchKey"
                                placeholder="Cari data global..."
                            />
                        </form>
                    </div>
                </div>

                <div class="flex items-center ml-auto space-x-2 lg:space-x-4">
                    <button v-if="!isVendor" @click="isMobileSearchOpen = !isMobileSearchOpen" class="flex md:hidden btn btn-ghost btn-sm btn-circle text-base-content/70 hover:bg-base-200">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="w-5 h-5">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                        </svg>
                    </button>

                    <!-- Icon Live Chat (identik dengan ThemeSwitcher) -->
                    <Link
                        v-if="!isVendor"
                        :href="liveChatHref"
                        title="Live Chat"
                        aria-label="Live Chat"
                        class="relative btn btn-ghost btn-circle"
                    >
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="2"
                                d="M12 20.25c4.97 0 9-3.694 9-8.25s-4.03-8.25-9-8.25S3 7.444 3 12c0 2.104.859 4.023 2.273 5.485.432.447.74 1.04.586 1.641a4.483 4.483 0 01-.923 1.785A5.969 5.969 0 006 21c1.282 0 2.47-.402 3.445-1.087.81.22 1.668.337 2.555.337z"
                            />
                        </svg>
                        <span
                            v-if="formattedLiveChatBadge"
                            class="absolute -top-0.5 -right-0.5 min-w-4.5 h-4.5 px-1 flex items-center justify-center rounded-full bg-error text-error-content text-[10px] font-black leading-none"
                        >
                            {{ formattedLiveChatBadge }}
                        </span>
                    </Link>

                    <ThemeSwitcher />
                    <div class="h-6 w-0.5 bg-base-300 mx-1"></div>

                    <Dropdown align="right" width="56">
                        <template #trigger>
                            <button type="button" class="flex items-center gap-3 px-2 py-1.5 font-bold normal-case transition-all btn btn-ghost btn-sm rounded-xl hover:bg-base-200 ring-1 ring-base-300/50">
                                <div class="shadow-sm avatar placeholder">
                                    <div class="flex items-center justify-center w-8 h-8 text-white rounded-lg bg-primary">
                                        <span class="text-sm font-black">{{ $page.props.auth.user.name.charAt(0).toUpperCase() }}</span>
                                    </div>
                                </div>
                                <div class="hidden sm:flex sm:flex-col sm:items-start sm:justify-center">
                                    <span class="text-xs leading-none opacity-80">{{ $page.props.auth.user.name }}</span>
                                    <span class="text-[9px] leading-none text-primary mt-1 uppercase tracking-wider">{{ $page.props.auth.user.role }}</span>
                                </div>
                                <svg class="hidden w-4 h-4 ml-1 opacity-50 sm:block" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                            </button>
                        </template>

                        <template #content>
                            <div class="px-3 py-2 text-[10px] font-black text-base-content/40 uppercase tracking-widest border-b border-base-200 mb-1">
                                Menu Pengguna
                            </div>
                            <Link :href="route('profil.edit')" class="flex items-center gap-3 w-full px-3 py-2.5 text-sm font-bold text-base-content/80 rounded-lg hover:bg-base-200 hover:text-primary transition-colors">
                                <svg class="w-4 h-4 opacity-70" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                                Profil Saya
                            </Link>
                            <Link :href="route('absensi.index')" class="flex items-center gap-3 w-full px-3 py-2.5 mt-1 text-sm font-bold text-base-content/80 rounded-lg hover:bg-base-200 hover:text-primary transition-colors">
                                <svg class="w-4 h-4 opacity-70" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 10.5a3 3 0 11-6 0 3 3 0 016 0z" /><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1115 0z" /></svg>
                                Absensi Saya
                            </Link>
                            <Link :href="route('logout')" method="post" as="button" class="flex items-center gap-3 w-full px-3 py-2.5 mt-1 text-sm font-bold text-error rounded-lg hover:bg-error/10 transition-colors">
                                <svg class="w-4 h-4 opacity-70" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>
                                Keluar Sistem
                            </Link>
                        </template>
                    </Dropdown>
                </div>
            </nav>

            <!-- BAR PENCARIAN KHUSUS MOBILE -->
            <div v-show="isMobileSearchOpen && !isVendor" class="sticky z-20 px-4 py-3 border-b shadow-sm md:hidden bg-base-100 border-base-300 animate-in fade-in slide-in-from-top-2 top-16">
                <form @submit.prevent="doGlobalSearch" class="relative">
                    <CustomInputSearch
                        v-model="globalSearchKey"
                        placeholder="Cari data global..."
                        class="w-full"
                    />
                    <button type="button" @click="isMobileSearchOpen = false" class="absolute right-1 top-1 btn btn-ghost btn-sm btn-circle text-base-content/50 hover:text-error">
                         <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" class="w-4 h-4"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </form>
            </div>

            <div class="w-full h-16 shrink-0"></div>

            <CustomAlert />

            <header v-if="$slots.header" class="px-4 py-8 duration-500 lg:px-8 animate-in fade-in slide-in-from-top-4">
                <div class="flex items-center gap-4">
                    <div class="w-2 h-10 bg-primary rounded-full shadow-[0_0_15px_rgba(56,133,248,0.4)]"></div>
                    <slot name="header" />
                </div>
            </header>

            <main class="flex-1 w-full min-w-0 px-4 lg:px-8" :class="isLiveChatPage ? 'pb-4 md:pb-6' : 'pb-24 md:pb-12'">
                <slot />
            </main>
        </div>

        <div class="toast toast-end toast-bottom" style="z-index: 99999;">
            <div v-for="notif in notifikasiBanyak" :key="notif.id"
                class="border-l-4 shadow-lg alert bg-base-100 animate-bounce"
                :class="notif.tipe === 'produksi' ? 'border-warning' : 'border-success'">

                <svg v-if="notif.tipe === 'pesanan'" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" class="w-6 h-6 stroke-success shrink-0"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                <svg v-else-if="notif.tipe === 'produksi'" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" class="w-6 h-6 stroke-warning shrink-0"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11.42 15.17L17.25 21A2.652 2.652 0 0021 17.25l-5.83-5.83M15.17 11.42L21 5.58A2.652 2.652 0 0017.25 1.83l-5.83 5.83m-3.84 3.84L1.83 17.25A2.652 2.652 0 005.58 21l5.83-5.83m-3.84-3.84L1.83 5.58A2.652 2.652 0 015.58 1.83l5.83 5.83"></path></svg>

                <div>
                    <h3 class="text-sm font-bold" :class="notif.tipe === 'produksi' ? 'text-warning' : 'text-success'">
                        {{ notif.judul }}
                    </h3>
                    <div class="text-xs opacity-80">{{ notif.pesan }}</div>
                </div>
            </div>
        </div>
    </div>
</template>
