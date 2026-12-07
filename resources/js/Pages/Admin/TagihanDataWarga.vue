<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import DemoToast from '@/Components/DemoToast.vue';
import { useDemoGuard } from '@/composables/useDemoGuard';

import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Search, X, Settings2, PhoneForwarded, Receipt } from 'lucide-vue-next';

const props = defineProps({
 dues: Array,
 isAutoReminderEnabled: Boolean,
 tarif: Object,
});

const { isDemo, demoGuard } = useDemoGuard();

const searchQuery = ref('');
const filteredDues = computed(() => {
 const q = searchQuery.value.toLowerCase().trim();
 if (!q) return props.dues;
 return props.dues.filter(d =>
 d.house.toLowerCase().includes(q) || d.owner.toLowerCase().includes(q)
 );
});

// --- Flash ---
const page = usePage();
const flash = computed(() => page.props.flash || {});
const showFlash = ref(true);

// --- Auto Reminder ---
import { router } from '@inertiajs/vue3';

const isAutoReminderLoading = ref(false);
const toggleAutoReminder = () => {
    isAutoReminderLoading.value = true;
    router.post(route('admin.settings.toggle-auto-reminder'), {}, {
        preserveScroll: true,
        onFinish: () => {
            isAutoReminderLoading.value = false;
            showFlash.value = true;
        }
    });
};

// --- Bulk Update (rentang bulan) ---
const thisMonth = new Date().toISOString().slice(0, 7); // YYYY-MM
const bulkForm = useForm({
 amount_berpenghuni: null,
 amount_kosong: null,
 amount_tersambung: null,
 from_period: thisMonth,
 to_period: `${new Date().getFullYear()}-12`,
 save_as_tarif: true,
});
const bulkDisplay = ref({ amount_berpenghuni: '', amount_kosong: '', amount_tersambung: '' });
const bulkFields = [
 { key: 'amount_berpenghuni', label: 'Berpenghuni', tarifKey: 'berpenghuni' },
 { key: 'amount_kosong', label: 'Kosong', tarifKey: 'kosong' },
 { key: 'amount_tersambung', label: 'Tersambung 1 meteran /rumah', tarifKey: 'tersambung' },
];
const bulkEmpty = computed(() => bulkFields.every(f => bulkForm[f.key] === null));

const handleBulkInput = (e, field) => {
 const value = e.target.value.replace(/\D/g, '');
 if (value === '') {
 bulkForm[field] = null;
 bulkDisplay.value[field] = '';
 return;
 }
 const num = parseInt(value, 10);
 bulkForm[field] = num;
 bulkDisplay.value[field] = formatNumber(num);
};

const submitBulkUpdate = () => {
 if (bulkEmpty.value) return;
 bulkForm.post(route('admin.tagihan.bulk-update'), {
 preserveScroll: true,
 onSuccess: () => {
 bulkFields.forEach(f => { bulkForm[f.key] = null; bulkDisplay.value[f.key] = ''; });
 showFlash.value = true;
 },
 onError: () => { showFlash.value = true; },
 });
};

const isModalOpen = ref(false);
const selectedDue = ref(null);
const displayAmount = ref('');

const form = useForm({
 amount: '',
});

const formatNumber = (num) => {
 if (!num && num !== 0) return '';
 return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ".");
};

const openEditModal = (due) => {
 selectedDue.value = due;
 form.amount = due.amount;
 displayAmount.value = formatNumber(due.amount);
 isModalOpen.value = true;
};

const handleInput = (e) => {
 let value = e.target.value.replace(/\D/g, '');
 if (value === '') {
 form.amount = '';
 displayAmount.value = '';
 return;
 }
 const numericValue = parseInt(value, 10);
 form.amount = numericValue;
 displayAmount.value = formatNumber(numericValue);
};

const submitUpdate = () => {
 if (!selectedDue.value || form.amount === '') return;

 form.patch(route('admin.due.update', selectedDue.value.id), {
 preserveScroll: true,
 onSuccess: () => {
 isModalOpen.value = false;
 },
 });
};

const formatCurrency = (amount) => {
 return new Intl.NumberFormat('id-ID', {
 style: 'currency',
 currency: 'IDR',
 minimumFractionDigits: 0,
 maximumFractionDigits: 0,
 }).format(amount);
};
</script>

<template>
 <Head title="Tagihan Data Warga" />

 <AuthenticatedLayout>
 <template #header>
 <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
 <div>
 <h2 class="text-2xl font-bold text-slate-900 flex items-center gap-2">
 <Receipt class="w-6 h-6 text-indigo-600" />
 Tagihan Iuran Warga
 </h2>
 <p class="text-slate-500 mt-1 uppercase text-sm tracking-wider font-medium">
 Kelola Besaran Tagihan Per Rumah
 </p>
 </div>
 </div>
 </template>

 <div class="py-12">
 <div class="mx-auto max-w-7xl sm:px-6 lg:px-8">
 <Card>
 <CardHeader>
 <CardTitle>Daftar Tagihan (Bulan Ini)</CardTitle>
 <p class="text-sm text-muted-foreground">
 Halaman ini khusus untuk mengatur besaran tagihan per rumah. Untuk input pembayaran, silakan gunakan menu <b>Kalender Iuran</b>.
 </p>
 </CardHeader>
 <CardContent>
 <!-- Flash Message -->
 <div v-if="showFlash && (flash.success || flash.error)" class="mb-4 rounded-lg px-4 py-3 text-sm flex items-center justify-between" :class="flash.success ? 'bg-green-50 text-green-700 border border-green-200' : 'bg-red-50 text-red-700 border border-red-200'">
 <span>{{ flash.success || flash.error }}</span>
 <button @click="showFlash = false" class="ml-2 text-current opacity-60 hover:opacity-100">&times;</button>
 </div>

 <!-- Auto Reminder Toggle -->
 <div class="mb-4 rounded-lg border border-indigo-100 bg-indigo-50/50 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4" :class="isDemo ? 'opacity-60' : ''">
 <div>
 <div class="flex items-center gap-2 mb-1">
 <PhoneForwarded class="w-4 h-4 text-indigo-600" />
 <span class="text-sm font-semibold text-indigo-900">Auto-Reminder WhatsApp (Tgl 9)</span>
 <Badge :variant="isAutoReminderEnabled ? 'default' : 'secondary'" :class="isAutoReminderEnabled ? 'bg-indigo-600' : ''">
 {{ isAutoReminderEnabled ? 'AKTIF' : 'NONAKTIF' }}
 </Badge>
 </div>
 <p class="text-[11px] text-indigo-700/70 font-medium">Otomatis mengirim pesan WA ke warga yang belum lunas (Reguler) pada tanggal 9 jam 10:00 WITA tiap bulannya.</p>
 </div>
 <Button 
 @click="demoGuard() && toggleAutoReminder()" 
 :disabled="isAutoReminderLoading" 
 :variant="isAutoReminderEnabled ? 'destructive' : 'default'" 
 class="shrink-0 text-xs h-8 sm:w-auto w-full font-semibold shadow-sm"
 :class="[!isAutoReminderEnabled ? 'bg-indigo-600 hover:bg-indigo-700' : '', isDemo ? 'cursor-not-allowed' : '']"
 >
 {{ isAutoReminderEnabled ? 'Matikan Reminder' : 'Aktifkan Reminder' }}
 </Button>
 </div>

 <!-- Bulk Update -->
 <div class="mb-5 rounded-lg border bg-slate-50 p-4" :class="isDemo ? 'opacity-60' : ''">
 <div class="flex flex-wrap items-center gap-2 mb-3">
 <Settings2 class="w-4 h-4 text-muted-foreground" />
 <span class="text-sm font-semibold">Atur Nominal Massal</span>
 <span v-if="tarif" class="text-[11px] text-muted-foreground">
 — Tarif aktif: Berpenghuni Rp {{ formatNumber(tarif.berpenghuni) }} · Kosong Rp {{ formatNumber(tarif.kosong) }} · Tersambung Rp {{ formatNumber(tarif.tersambung) }}/rumah
 </span>
 </div>
 <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
 <div v-for="f in bulkFields" :key="f.key">
 <Label class="text-xs text-muted-foreground mb-1 block">{{ f.label }} (Rp)</Label>
 <Input
 :modelValue="bulkDisplay[f.key]"
 @input="handleBulkInput($event, f.key)"
 type="text"
 inputmode="numeric"
 :placeholder="tarif ? formatNumber(tarif[f.tarifKey]) : ''"
 class="h-9 text-sm font-semibold"
 />
 </div>
 </div>
 <div class="flex flex-col sm:flex-row sm:items-end gap-3 mt-3">
 <div>
 <Label class="text-xs text-muted-foreground mb-1 block">Mulai bulan</Label>
 <Input v-model="bulkForm.from_period" type="month" class="h-9 text-sm" />
 </div>
 <div>
 <Label class="text-xs text-muted-foreground mb-1 block">Sampai bulan</Label>
 <Input v-model="bulkForm.to_period" type="month" class="h-9 text-sm" />
 </div>
 <label class="flex items-center gap-2 text-xs text-slate-600 sm:pb-2 cursor-pointer">
 <input v-model="bulkForm.save_as_tarif" type="checkbox" class="rounded border-slate-300" />
 Simpan juga sebagai tarif default
 </label>
 <Button
 @click="demoGuard() && submitBulkUpdate()"
 :disabled="bulkForm.processing || bulkEmpty || !bulkForm.from_period || !bulkForm.to_period"
 size="sm"
 class="shrink-0 sm:ml-auto"
 :class="isDemo ? 'cursor-not-allowed' : ''"
 >
 Terapkan
 </Button>
 </div>
 <p v-if="bulkForm.errors.from_period || bulkForm.errors.to_period" class="text-xs text-red-600 mt-2">
 {{ bulkForm.errors.from_period || bulkForm.errors.to_period }}
 </p>
 <p class="text-[11px] text-muted-foreground mt-2 italic">
 *Kosongkan kategori yang tidak ingin diubah. Tagihan yang sudah lunas tidak diubah.
 Tarif default dipakai untuk tagihan tahun baru (dues:generate) dan rumah yang baru ditambahkan.
 </p>
 </div>

 <!-- Search -->
 <div class="mb-4 relative max-w-xs">
 <Search class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-muted-foreground" />
 <Input
 v-model="searchQuery"
 type="text"
 placeholder="Cari rumah atau pemilik..."
 class="pl-9 pr-8 h-9 text-sm"
 />
 <button v-if="searchQuery" @click="searchQuery = ''" class="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground">
 <X class="w-4 h-4" />
 </button>
 </div>

 <Table>
 <TableHeader>
 <TableRow>
 <TableHead>Rumah</TableHead>
 <TableHead>Pemilik</TableHead>
 <TableHead>Nominal Tagihan</TableHead>
 <TableHead class="text-center w-32">Action</TableHead>
 </TableRow>
 </TableHeader>
 <TableBody>
 <TableRow v-for="due in filteredDues" :key="due.id">
 <TableCell class="font-bold">{{ due.house }}</TableCell>
 <TableCell>{{ due.owner }}</TableCell>
 <TableCell class="font-semibold text-slate-900">
 {{ formatCurrency(due.amount) }}
 </TableCell>
 <TableCell class="text-center">
 <Button
 variant="outline"
 size="sm"
 @click="demoGuard() && openEditModal(due)"
 :class="isDemo ? 'opacity-40 cursor-not-allowed' : ''"
 >
 Ubah Tagihan
 </Button>
 </TableCell>
 </TableRow>
 </TableBody>
 </Table>
 </CardContent>
 </Card>
 </div>
 </div>

 <!-- Edit Bill Modal -->
 <Dialog :open="isModalOpen" @update:open="isModalOpen = $event">
 <DialogContent class="sm:max-w-md">
 <DialogHeader>
 <DialogTitle>Ubah Nominal Tagihan</DialogTitle>
 </DialogHeader>
 
 <div v-if="selectedDue" class="space-y-4 py-4">
 <div class="rounded-lg border bg-muted/30 p-4 text-sm space-y-2">
 <div class="flex justify-between">
 <span class="text-muted-foreground">Rumah:</span>
 <span class="font-bold">{{ selectedDue.house }}</span>
 </div>
 <div class="flex justify-between">
 <span class="text-muted-foreground">Pemilik:</span>
 <span>{{ selectedDue.owner }}</span>
 </div>
 </div>

 <div class="space-y-3">
 <Label class="text-sm font-bold">Nominal Tagihan Baru (Rp)</Label>
 <div class="relative">
 <span class="absolute left-3 top-1/2 -translate-y-1/2 font-bold text-slate-400">Rp</span>
 <Input
 :modelValue="displayAmount"
 @input="handleInput"
 type="text"
 class="pl-10 h-10 text-lg font-bold"
 autofocus
 />
 </div>
 <p class="text-[11px] text-muted-foreground italic">
 *Perubahan ini akan memperbarui nilai tagihan dasar rumah ini untuk bulan berjalan.
 </p>
 </div>
 </div>

 <DialogFooter>
 <div class="flex justify-end gap-2 w-full">
 <Button type="button" variant="ghost" @click="isModalOpen = false">
 Batal
 </Button>
 <Button type="submit" @click="submitUpdate" :disabled="form.processing">
 Simpan Perubahan
 </Button>
 </div>
 </DialogFooter>
 </DialogContent>
 </Dialog>
 <DemoToast />
 </AuthenticatedLayout>
</template>
