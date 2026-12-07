<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Carbon\Carbon;
use App\Models\Due;
use App\Models\House;
use App\Models\Payment;
use App\Models\Expense;
use App\Models\MonthlyBalance;
use App\Models\Setting;
use App\Services\FonnteService;
use App\Services\DuesService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    private function censorName(?string $name): string
    {
        if (!$name) return '-';
        return preg_replace_callback('/\b(\w)(\w+)\b/u', function ($m) {
            return $m[1] . str_repeat('*', mb_strlen($m[2]));
        }, $name);
    }
    public function index(Request $request)
    {
        $role = auth()->user()->role;
        if (!in_array($role, ['admin', 'demo', 'ketua'])) {
            return redirect()->route('dashboard');
        }

        // Ketua: render dashboard minimal (cuma profil completion, tanpa data keuangan)
        if ($role === 'ketua') {
            $housesWithOwner = House::with([
                    'owner.residentProfile.idCards',
                    'tenant.residentProfile.idCards',
                ])
                ->whereNotNull('owner_id')
                ->orderByRaw("REGEXP_SUBSTR(blok, '^[A-Za-z]+') ASC")
                ->orderByRaw("CAST(REGEXP_SUBSTR(blok, '[0-9]+') AS UNSIGNED) ASC")
                ->orderByRaw('CAST(nomor AS UNSIGNED) ASC')
                ->get();

            $slotSummary = function ($user) {
                if (!$user) return null;
                $p = $user->residentProfile;
                $hasKk = $p && !empty($p->kk_path);
                $ktpCount = $p ? $p->idCards->count() : 0;
                $hasKtp = $ktpCount > 0;
                $status = $hasKk && $hasKtp ? 'lengkap' : (($hasKk || $hasKtp) ? 'sebagian' : 'belum');
                return [
                    'name' => $user->name,
                    'has_kk' => $hasKk,
                    'has_ktp' => $hasKtp,
                    'ktp_count' => $ktpCount,
                    'status' => $status,
                ];
            };

            $profileStatuses = $housesWithOwner->map(function ($house) use ($slotSummary) {
                $owner = $slotSummary($house->owner);
                $tenant = $slotSummary($house->tenant);

                // Overall status: gabungan owner + tenant (kalau ada tenant)
                $slots = array_filter([$owner, $tenant]);
                $statuses = array_column($slots, 'status');

                $allLengkap = count($statuses) > 0 && !in_array('sebagian', $statuses) && !in_array('belum', $statuses);
                $allBelum = count($statuses) > 0 && count(array_unique($statuses)) === 1 && $statuses[0] === 'belum';

                if ($allLengkap) {
                    $overall = 'lengkap';
                } elseif ($allBelum) {
                    $overall = 'belum';
                } else {
                    $overall = 'sebagian';
                }

                return [
                    'name' => $house->blok . '/' . $house->nomor,
                    'status' => $overall,
                    'has_tenant' => (bool) $house->tenant,
                    'owner' => $owner,
                    'tenant' => $tenant,
                ];
            })->values();

            return Inertia::render('Admin/KetuaDashboard', [
                'profileStatuses' => $profileStatuses,
            ]);
        }

        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);
        $period = Carbon::createFromDate($year, $month, 1);

        // 1. Rumah yang belum lunas pada bulan tertentu
        $dues = Due::with(['house.owner', 'payments'])
            ->where('period', $period->format('Y-m-d'))
            ->whereIn('status', ['unpaid', 'overdue'])
            ->join('houses', 'dues.house_id', '=', 'houses.id')
            ->orderByRaw("REGEXP_SUBSTR(houses.blok, '^[A-Za-z]+') ASC")
            ->orderByRaw("CAST(REGEXP_SUBSTR(houses.blok, '[0-9]+') AS UNSIGNED) ASC")
            ->orderByRaw('CAST(houses.nomor AS UNSIGNED) ASC')
            ->select('dues.*')
            ->get();

        $unpaidHouses = $dues->map(function ($due) {
            $paidWajib = $due->payments->where('status', 'verified')->sum('amount_wajib');
            $remaining = max(0, $due->amount - $paidWajib);
            if ($remaining <= 0) return null;

            return [
                'name' => $due->house->blok . '/' . $due->house->nomor,
                'remaining' => $remaining,
            ];
        })->filter()->values();

        // 2. Saldo akhir per bulan (Jan–Des tahun terpilih)
        $saldoPerBulan = [];
        for ($m = 1; $m <= 12; $m++) {
            $p = Carbon::createFromDate($year, $m, 1);

            $manualBalance = MonthlyBalance::where('period', $p->format('Y-m-d'))->first();
            $saldoAwal = $manualBalance
                ? (float) $manualBalance->initial_balance
                : ($m === 1 ? 0 : ($saldoPerBulan[$m - 1] ?? 0));

            $income = Payment::where('status', 'verified')
                ->whereYear('payment_date', $year)
                ->whereMonth('payment_date', $m)
                ->selectRaw('COALESCE(SUM(amount_wajib), 0) + COALESCE(SUM(amount_sukarela), 0) as total')
                ->value('total') ?? 0;

            $expenses = Expense::whereYear('date', $year)
                ->whereMonth('date', $m)
                ->sum('amount') ?? 0;

            $saldoPerBulan[$m] = (float) ($saldoAwal + $income - $expenses);
        }

        // 3. Status kelengkapan Profil Warga (KK & KTP) per rumah
        $housesWithOwner = House::with(['owner.residentProfile.idCards'])
            ->whereNotNull('owner_id')
            ->orderByRaw("REGEXP_SUBSTR(blok, '^[A-Za-z]+') ASC")
            ->orderByRaw("CAST(REGEXP_SUBSTR(blok, '[0-9]+') AS UNSIGNED) ASC")
            ->orderByRaw('CAST(nomor AS UNSIGNED) ASC')
            ->get();

        $profileStatuses = $housesWithOwner->map(function ($house) {
            $profile = $house->owner?->residentProfile;
            $hasKk = $profile && !empty($profile->kk_path);
            $ktpCount = $profile ? $profile->idCards->count() : 0;
            $hasKtp = $ktpCount > 0;

            if ($hasKk && $hasKtp) {
                $status = 'lengkap';
            } elseif ($hasKk || $hasKtp) {
                $status = 'sebagian';
            } else {
                $status = 'belum';
            }

            return [
                'name' => $house->blok . '/' . $house->nomor,
                'status' => $status,
                'has_kk' => $hasKk,
                'has_ktp' => $hasKtp,
                'ktp_count' => $ktpCount,
            ];
        })->values();

        return Inertia::render('Admin/Dashboard', [
            'unpaidHouses' => $unpaidHouses,
            'saldoPerBulan' => array_values($saldoPerBulan),
            'profileStatuses' => $profileStatuses,
            'year' => $year,
            'month' => $month,
        ]);
    }

    public function tagihan()
    {
        if (!in_array(auth()->user()->role, ['admin', 'demo'])) {
            return redirect()->route('dashboard');
        }

        $currentPeriod = Carbon::today()->startOfMonth();

        // Get list of dues for "Tagihan Data Warga" page
        $dues = Due::with(['house.owner'])
            ->where('period', $currentPeriod)
            ->join('houses', 'dues.house_id', '=', 'houses.id')
            ->orderByRaw("REGEXP_SUBSTR(houses.blok, '^[A-Za-z]+') ASC")
            ->orderByRaw("CAST(REGEXP_SUBSTR(houses.blok, '[0-9]+') AS UNSIGNED) ASC")
            ->orderByRaw('CAST(houses.nomor AS UNSIGNED) ASC')
            ->orderBy('houses.nomor')
            ->select('dues.*')
            ->get()
            ->map(function ($due) {
                $isDemo = auth()->user()->role === 'demo';
                $ownerName = $due->house->owner ? $due->house->owner->name : 'No Owner';
                return [
                    'id' => $due->id,
                    'house' => $due->house->blok . '/' . $due->house->nomor,
                    'owner' => $isDemo ? $this->censorName($ownerName) : $ownerName,
                    'amount' => $due->amount,
                    'status' => $due->status,
                ];
            });

        $autoReminderSetting = Setting::find('auto_reminder');
        $isAutoReminderEnabled = $autoReminderSetting ? ($autoReminderSetting->value === '1') : false;

        return Inertia::render('Admin/TagihanDataWarga', [
            'dues' => $dues,
            'isAutoReminderEnabled' => $isAutoReminderEnabled,
            'tarif' => DuesService::tarif(),
        ]);
    }

    public function toggleAutoReminder(Request $request)
    {
        $setting = Setting::firstOrCreate(
            ['key' => 'auto_reminder'],
            ['value' => '0']
        );

        $newValue = $setting->value === '1' ? '0' : '1';
        $setting->update(['value' => $newValue]);

        $statusMessage = $newValue === '1' ? 'diaktifkan' : 'dinonaktifkan';
        return back()->with('success', "Fitur Auto-Reminder WA berhasil {$statusMessage}.");
    }

    public function bulkUpdateDues(Request $request)
    {
        if (auth()->user()->role !== 'admin') {
            return back()->with('error', 'Tidak diizinkan.');
        }

        $request->validate([
            'amount_berpenghuni' => 'nullable|numeric|min:0|max:99999999',
            'amount_kosong'      => 'nullable|numeric|min:0|max:99999999',
            'amount_tersambung'  => 'nullable|numeric|min:0|max:99999999',
            'from_period'        => 'required|date_format:Y-m',
            'to_period'          => 'required|date_format:Y-m',
            'save_as_tarif'      => 'boolean',
        ]);

        $nominal = [
            'berpenghuni' => $request->amount_berpenghuni,
            'kosong'      => $request->amount_kosong,
            'tersambung'  => $request->amount_tersambung,
        ];

        if (collect($nominal)->every(fn ($v) => $v === null)) {
            return back()->with('error', 'Minimal isi salah satu nominal.');
        }

        $from = Carbon::createFromFormat('Y-m-d', $request->from_period . '-01')->startOfMonth();
        $to   = Carbon::createFromFormat('Y-m-d', $request->to_period . '-01')->startOfMonth();

        if ($from->gt($to)) {
            return back()->with('error', 'Bulan awal tidak boleh setelah bulan akhir.');
        }

        // Tagihan yang sudah lunas tidak diubah (warga sudah bayar dengan tarif saat itu).
        $dues = Due::with('house')
            ->whereBetween('period', [$from->toDateString(), $to->toDateString()])
            ->where('status', '!=', 'paid')
            ->get();

        $kategoriCache = [];
        $updated = 0;
        $skippedPaid = Due::whereBetween('period', [$from->toDateString(), $to->toDateString()])
            ->where('status', 'paid')
            ->count();

        DB::transaction(function () use ($dues, $nominal, &$kategoriCache, &$updated, $request) {
            foreach ($dues as $due) {
                if (!$due->house || $due->house->is_subsidized) {
                    continue;
                }

                $kategori = $kategoriCache[$due->house_id] ??= DuesService::kategori($due->house);
                $amount = $nominal[$kategori];

                if ($amount === null || (float) $due->amount === (float) $amount) {
                    continue;
                }

                $paidWajib = $due->payments()->where('status', 'verified')->sum('amount_wajib');
                $due->update([
                    'amount' => $amount,
                    'status' => ($amount > 0 && $paidWajib >= $amount) ? 'paid' : $due->status,
                ]);
                $updated++;
            }

            if ($request->boolean('save_as_tarif')) {
                DuesService::simpanTarif($nominal);
            }
        });

        $label = $from->translatedFormat('F Y') . ($from->eq($to) ? '' : ' s/d ' . $to->translatedFormat('F Y'));
        $msg = "Berhasil memperbarui {$updated} tagihan ({$label}).";
        if ($skippedPaid > 0) {
            $msg .= " {$skippedPaid} tagihan yang sudah lunas tidak diubah.";
        }
        if ($request->boolean('save_as_tarif')) {
            $msg .= ' Tarif default ikut disimpan.';
        }

        return back()->with('success', $msg);
    }

    public function updateDue(Request $request, Due $due)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0',
        ]);

        $due->update(['amount' => $request->amount]);

        // Recalculate status berdasarkan nominal baru
        $totalPaidWajib = $due->payments()->where('status', 'verified')->sum('amount_wajib');
        if ((float) $request->amount > 0 && $totalPaidWajib >= (float) $request->amount) {
            $due->update(['status' => 'paid']);
        } elseif ($due->status === 'paid') {
            // Nominal dinaikkan melebihi yang sudah dibayar → kembalikan ke unpaid
            $due->update(['status' => 'unpaid']);
        }

        return back()->with('success', 'Nominal tagihan berhasil diperbarui.');
    }

    public function calendar(Request $request)
    {
        if (!in_array(auth()->user()->role, ['admin', 'demo'])) {
            return redirect()->route('dashboard');
        }

        $year = $request->input('year', now()->year);

        $houses = House::with(['owner', 'tenant'])
            ->orderByRaw("REGEXP_SUBSTR(blok, '^[A-Za-z]+') ASC")
            ->orderByRaw("CAST(REGEXP_SUBSTR(blok, '[0-9]+') AS UNSIGNED) ASC")
            ->orderByRaw('CAST(nomor AS UNSIGNED) ASC')
            ->orderBy('nomor')
            ->get();
        // Get dues with payments to calculate paid amount
        $dues = Due::with('payments')
            ->whereYear('period', $year)
            ->get();

        // Pre-group dues by "house_id-month" for O(1) lookup instead of O(N) filter per cell
        $duesGrouped = $dues->keyBy(function ($d) {
            return $d->house_id . '-' . Carbon::parse($d->period)->month;
        });

        $isDemo = auth()->user()->role === 'demo';
        $calendar = $houses->map(function ($house) use ($duesGrouped, $isDemo) {
            $ownerName = $house->owner ? $house->owner->name : '-';
            $tenantName = $house->tenant ? $house->tenant->name : null;
            $data = [
                'id' => $house->id,
                'name' => $house->blok . '/' . $house->nomor,
                'owner' => $isDemo ? $this->censorName($ownerName) : $ownerName,
                'tenant' => $tenantName ? ($isDemo ? $this->censorName($tenantName) : $tenantName) : null,
                'resident_status' => $house->resident_status,
                'phone' => $house->owner ? $house->owner->phone_number : null,
                'is_subsidized' => (bool)$house->is_subsidized,
                'months' => [],
                'total_unpaid' => 0,
                'unpaid_months_count' => 0,
            ];

            for ($m = 1; $m <= 12; $m++) {
                $monthDue = $duesGrouped->get($house->id . '-' . $m);

                // Calculate total verified payments for this due
                $paidAmount = 0;
                $manualPaymentId = null;
                $manualNotes = null;
                if ($monthDue) {
                    $paidAmount = $monthDue->payments->where('status', 'verified')->sum('amount_paid');
                    $manualPayment = $monthDue->payments->where('method', 'manual')->first();
                    $manualPaymentId = $manualPayment ? $manualPayment->id : null;
                    $manualNotes = $manualPayment ? $manualPayment->notes : null;
                    $manualPaymentDate = $manualPayment ? \Carbon\Carbon::parse($manualPayment->payment_date)->format('Y-m-d') : null;
                }

                $data['months'][$m] = [
                    'due_id' => $monthDue ? $monthDue->id : null,
                    'manual_payment_id' => $manualPaymentId,
                    'manual_notes' => $manualNotes,
                    'manual_payment_date' => $manualPaymentDate ?? null,
                    'status' => $monthDue ? $monthDue->status : 'none',
                    'bill_amount' => $monthDue ? $monthDue->amount : 0,
                    'paid_amount' => $paidAmount,
                    'is_paid' => $monthDue ? ($monthDue->status === 'paid') : false,
                ];

                // Aggregate unpaid
                if ($monthDue && $monthDue->status !== 'paid') {
                    $unpaid = max(0, $monthDue->amount - $paidAmount);
                    if ($unpaid > 0) {
                        $data['total_unpaid'] += $unpaid;
                        $data['unpaid_months_count']++;
                    }
                }
            }
            return $data;
        });

        return Inertia::render('Admin/Calendar', [
            'calendar' => $calendar,
            'year' => (int) $year,
        ]);
    }

    public function exportCalendarPdf(Request $request)
    {
        $year = (int) $request->input('year', now()->year);
        $currentYear = (int) now()->year;
        $currentMonth = (int) now()->month;

        // Cutoff bulan untuk perhitungan utang
        // Bulan berjalan belum dihitung — hanya s.d. bulan lalu
        if ($year < $currentYear) {
            $debtCutoffMonth = 12;
        } elseif ($year > $currentYear) {
            $debtCutoffMonth = 0;
        } else {
            $debtCutoffMonth = $currentMonth - 1; // April → hitung s.d. Maret
        }

        $houses = House::with('owner')
            ->orderByRaw("REGEXP_SUBSTR(blok, '^[A-Za-z]+') ASC")
            ->orderByRaw("CAST(REGEXP_SUBSTR(blok, '[0-9]+') AS UNSIGNED) ASC")
            ->orderByRaw('CAST(nomor AS UNSIGNED) ASC')
            ->orderBy('nomor')
            ->get();

        $dues = Due::with('payments')
            ->whereYear('period', $year)
            ->get();

        $duesGrouped = $dues->keyBy(function ($d) {
            return $d->house_id . '-' . Carbon::parse($d->period)->month;
        });

        $calendar = $houses->map(function ($house) use ($duesGrouped, $debtCutoffMonth) {
            $data = [
                'name' => $house->blok . '/' . $house->nomor,
                'is_subsidized' => (bool)$house->is_subsidized,
                'months' => [],
                'total_debt' => 0,
            ];

            // Cari bulan pertama ada pembayaran (firstPaidMonth)
            // Utang hanya dihitung mulai dari bulan tersebut ke depan
            $firstPaidMonth = null;
            for ($m = 1; $m <= 12; $m++) {
                $monthDue = $duesGrouped->get($house->id . '-' . $m);
                if ($monthDue) {
                    $paid = $monthDue->payments->where('status', 'verified')->sum('amount_paid');
                    if ($paid > 0) {
                        $firstPaidMonth = $m;
                        break;
                    }
                }
            }
            // Jika belum pernah bayar sama sekali, utang dihitung dari bulan 1
            $debtStartMonth = $firstPaidMonth ?? 1;

            for ($m = 1; $m <= 12; $m++) {
                $monthDue = $duesGrouped->get($house->id . '-' . $m);
                $paidAmount = 0;
                $billAmount = 0;
                if ($monthDue) {
                    $paidAmount = $monthDue->payments->where('status', 'verified')->sum('amount_paid');
                    $billAmount = (float) $monthDue->amount;
                }

                $data['months'][$m] = [
                    'status'      => $monthDue ? $monthDue->status : 'none',
                    'bill_amount' => $billAmount,
                    'paid_amount' => $paidAmount,
                ];

                // Akumulasi utang: hanya bulan >= firstPaidMonth, <= cutoff, belum lunas
                if ($monthDue && $monthDue->status !== 'paid'
                    && $m >= $debtStartMonth
                    && $m <= $debtCutoffMonth
                ) {
                    $data['total_debt'] += max(0, $billAmount - $paidAmount);
                }
            }

            return $data;
        })->toArray();

        $totalDebtAll = array_sum(array_column($calendar, 'total_debt'));

        $pdf = Pdf::loadView('reports.calendar', [
            'calendar'     => $calendar,
            'year'         => $year,
            'generatedAt'  => now()->translatedFormat('d F Y'),
            'totalDebtAll' => $totalDebtAll,
        ])->setPaper('a4', 'landscape');

        return $pdf->stream("Kalender_Iuran_RT44_{$year}.pdf");
    }

    /**
     * Compose broadcast message listing houses with 3+ and 6+ consecutive unpaid months.
     * Uses the same debt cutoff logic as exportCalendarPdf so numbers stay consistent with the PDF.
     */
    public function warningMessage(Request $request)
    {
        if (!in_array(auth()->user()->role, ['admin', 'demo'])) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $year = (int) $request->input('year', now()->year);
        $currentYear = (int) now()->year;
        $currentMonth = (int) now()->month;

        if ($year < $currentYear) {
            $cutoffMonth = 12;
        } elseif ($year > $currentYear) {
            $cutoffMonth = 0;
        } else {
            $cutoffMonth = $currentMonth - 1;
        }

        if ($cutoffMonth < 1) {
            return response()->json([
                'message' => "Belum ada data tunggakan untuk tahun {$year}.",
                'count_3' => 0,
                'count_6' => 0,
            ]);
        }

        $houses = House::orderByRaw("REGEXP_SUBSTR(blok, '^[A-Za-z]+') ASC")
            ->orderByRaw("CAST(REGEXP_SUBSTR(blok, '[0-9]+') AS UNSIGNED) ASC")
            ->orderByRaw('CAST(nomor AS UNSIGNED) ASC')
            ->orderBy('nomor')
            ->get();

        $dues = Due::with('payments')->whereYear('period', $year)->get();
        $duesGrouped = $dues->keyBy(function ($d) {
            return $d->house_id . '-' . Carbon::parse($d->period)->month;
        });

        // Konsisten dengan exportCalendarPdf: sebuah bulan hanya dihitung "menunggak" jika
        // masih ada sisa tagihan (amount - pembayaran terverifikasi > 0). Bulan dengan tagihan 0
        // (mis. dibebaskan admin) atau sudah lunas dianggap beres, sehingga memutus streak —
        // sama seperti perhitungan utang di PDF yang memakai max(0, bill - paid).
        // Streak dihitung mundur dari bulan cutoff, berhenti begitu ketemu bulan beres/tidak ada tagihan.
        $threeToFive = [];
        $sixPlus = [];

        foreach ($houses as $house) {
            $streak = 0;
            for ($m = $cutoffMonth; $m >= 1; $m--) {
                $due = $duesGrouped->get($house->id . '-' . $m);
                if (!$due || $due->status === 'paid') break;
                $paid = $due->payments->where('status', 'verified')->sum('amount_paid');
                $remaining = max(0, (float) $due->amount - $paid);
                if ($remaining <= 0) break; // tagihan 0 / terbayar penuh → bukan tunggakan, putus streak
                $streak++;
            }

            if ($streak >= 6) {
                $sixPlus[] = $house->blok . '/' . $house->nomor;
            } elseif ($streak >= 3) {
                $threeToFive[] = $house->blok . '/' . $house->nomor;
            }
        }

        $periodLabel = Carbon::create($year, $cutoffMonth, 1)->translatedFormat('F Y');

        $lines = [];
        $lines[] = "Assalamu'alaikum Bapak/Ibu warga RT 44,";
        $lines[] = "";
        $lines[] = "Sekadar informasi tambahan terkait tertib iuran bulanan, berdasarkan data Kalender Iuran per {$periodLabel}:";
        $lines[] = "";
        $lines[] = "🔸 Rumah dengan tunggakan *3 bulan atau lebih* untuk sementara *tidak akan dilayani pengambilan sampah* dan *tidak dijamin keamanannya* oleh petugas keamanan, sampai iuran dilunasi.";
        $lines[] = "🔸 Rumah dengan tunggakan *6 bulan berturut-turut atau lebih*, sebagai langkah lanjutan, *sambungan meteran air akan kami hentikan sementara*.";
        $lines[] = "";

        if (!empty($threeToFive)) {
            $lines[] = "*Menunggak 3-5 bulan (" . count($threeToFive) . " rumah):*";
            $lines[] = implode(', ', $threeToFive);
            $lines[] = "";
        }

        if (!empty($sixPlus)) {
            $lines[] = "*Menunggak ≥6 bulan berturut-turut (" . count($sixPlus) . " rumah):*";
            $lines[] = implode(', ', $sixPlus);
            $lines[] = "";
        }

        if (empty($threeToFive) && empty($sixPlus)) {
            $lines[] = "Alhamdulillah, saat ini tidak ada rumah dengan tunggakan 3 bulan atau lebih. 🙏";
            $lines[] = "";
        }

        $lines[] = "Mohon maaf apabila ada kekeliruan data, Bapak/Ibu dapat mengonfirmasi langsung ke pak Dios (Bendahara). Kami sangat mengharapkan kesadaran dan kerja sama seluruh warga demi kelancaran dan kenyamanan bersama.";
        $lines[] = "";
        $lines[] = "Terima kasih atas perhatian dan kerja samanya. 🙏";
        $lines[] = "";
        $lines[] = "Salam,";
        $lines[] = "*Pengurus RT 44*";

        return response()->json([
            'message' => implode("\n", $lines),
            'count_3' => count($threeToFive),
            'count_6' => count($sixPlus),
        ]);
    }

    public function kartuPreview(Request $request, House $house)
    {
        if (!in_array(auth()->user()->role, ['admin', 'demo'])) {
            return redirect()->route('dashboard');
        }

        $year = (int) $request->input('year', now()->year);

        $house->load('owner');

        $dues = Due::with(['payments' => function ($q) {
                $q->where('status', 'verified');
            }])
            ->where('house_id', $house->id)
            ->whereYear('period', $year)
            ->get()
            ->keyBy(function ($d) {
                return Carbon::parse($d->period)->month;
            });

        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        $rows = [];
        for ($m = 1; $m <= 12; $m++) {
            $due = $dues->get($m);

            if (!$due) {
                $rows[] = [
                    'bulan'        => $monthNames[$m],
                    'tagihan'      => 0,
                    'payment_date' => null,
                    'wajib'        => 0,
                    'sukarela'     => 0,
                    'status'       => 'none',
                    'notes'        => null,
                ];
                continue;
            }

            $verified      = $due->payments;
            $manualPayment = $verified->where('method', 'manual')->first();
            $latestPayment = $verified->sortByDesc('payment_date')->first();

            $rows[] = [
                'bulan'        => $monthNames[$m],
                'tagihan'      => $due->amount,
                'payment_date' => $latestPayment ? $latestPayment->payment_date : null,
                'wajib'        => $verified->sum('amount_wajib'),
                'sukarela'     => $verified->sum('amount_sukarela'),
                'status'       => $due->status,
                'notes'        => $manualPayment ? $manualPayment->notes : null,
            ];
        }

        $ttdPath = public_path('images/ttd-bendahara.png');
        $ttdBase64 = file_exists($ttdPath)
            ? 'data:image/png;base64,' . base64_encode(file_get_contents($ttdPath))
            : null;

        return view('reports.kartu', [
            'house'       => $house,
            'year'        => $year,
            'rows'        => $rows,
            'ttdBendahara' => $ttdBase64,
        ]);
    }

    public function storePayment(Request $request, Due $due)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0|max:99999999',
            'payment_date' => 'nullable|date|before_or_equal:today',
            'notes' => 'nullable|string|max:255',
        ], [
            'amount.max' => 'Nominal tidak boleh melebihi Rp 99.999.999.',
        ]);

        $house = $due->house;
        $amountPaid = $request->amount;
        $paymentDate = $request->payment_date ?? now()->toDateString();

        // Jika 0, hapus payment manual dan kembalikan status due
        if ($amountPaid == 0) {
            Payment::where('due_id', $due->id)->where('method', 'manual')->delete();

            $totalPaidWajib = $due->payments()->where('status', 'verified')->sum('amount_wajib');
            $due->update(['status' => $totalPaidWajib >= $due->amount ? 'paid' : 'unpaid']);

            return back()->with('success', 'Pembayaran manual berhasil dihapus.');
        }

        $wajibAmount = $due->amount;

        $amountWajib = min($amountPaid, $wajibAmount);
        $amountSukarela = max(0, $amountPaid - $wajibAmount);

        Payment::updateOrCreate(
            [
                'due_id' => $due->id,
                'method' => 'manual',
            ],
            [
                'recorded_by' => auth()->id(),
                'payer_id' => $house->owner_id,
                'amount_paid' => $amountPaid,
                'amount_wajib' => $amountWajib,
                'amount_sukarela' => $amountSukarela,
                'status' => 'verified',
                'verified_at' => now(),
                'payment_date' => $paymentDate,
                'notes' => $request->notes ?: null,
            ]
        );

        $totalPaidWajib = $due->payments()->where('status', 'verified')->sum('amount_wajib');

        if ($totalPaidWajib >= $due->amount) {
            $due->update(['status' => 'paid']);
        } else {
            $due->update(['status' => 'unpaid']);
        }

        return back()->with('success', 'Data pembayaran berhasil diperbarui.');
    }

    public function storeLumpSumPayment(Request $request, House $house)
    {
        $request->validate([
            'amount' => 'required|numeric|min:0|max:99999999',
            'payment_date' => 'nullable|date|before_or_equal:today',
            'year' => 'required|integer',
            'due_ids' => 'required|array|min:1',
            'due_ids.*' => 'integer|exists:dues,id',
            'notes' => 'nullable|string|max:255',
        ], [
            'amount.max' => 'Nominal tidak boleh melebihi Rp 99.999.999.',
        ]);

        $amountPaid = $request->amount;
        $paymentDate = $request->payment_date ?? now()->toDateString();
        $dueIds = $request->due_ids;

        // Ambil dues yang dipilih, pastikan milik rumah ini, urut dari terlama
        $selectedDues = Due::where('house_id', $house->id)
            ->whereIn('id', $dueIds)
            ->orderBy('period', 'asc')
            ->get();

        if ($selectedDues->isEmpty()) {
            return back()->with('error', 'Tidak ada tagihan yang dipilih.');
        }

        // Jika 0, hapus manual payment untuk dues yang dipilih
        if ($amountPaid == 0) {
            Payment::whereIn('due_id', $selectedDues->pluck('id'))->where('method', 'manual')->delete();

            foreach ($selectedDues as $due) {
                $totalPaidWajib = $due->payments()->where('status', 'verified')->sum('amount_wajib');
                $due->update(['status' => $totalPaidWajib >= $due->amount ? 'paid' : 'unpaid']);
            }

            return back()->with('success', 'Pembayaran manual untuk bulan yang dipilih berhasil dihapus.');
        }

        DB::beginTransaction();
        try {
            // Hapus manual payment lama untuk dues yang dipilih (reset, lalu alokasi ulang)
            Payment::whereIn('due_id', $selectedDues->pluck('id'))->where('method', 'manual')->delete();

            $remaining = $amountPaid;
            $lastAllocatedDue = null;

            foreach ($selectedDues as $due) {
                $existingPaidWajib = $due->payments()
                    ->where('status', 'verified')
                    ->where('method', '!=', 'manual')
                    ->sum('amount_wajib');
                $dueRemaining = max(0, $due->amount - $existingPaidWajib);

                if ($dueRemaining <= 0) {
                    $due->update(['status' => 'paid']);
                    continue;
                }

                if ($remaining <= 0) {
                    $due->update(['status' => 'unpaid']);
                    continue;
                }

                $allocate = min($remaining, $dueRemaining);
                $remaining -= $allocate;

                Payment::create([
                    'due_id' => $due->id,
                    'recorded_by' => auth()->id(),
                    'payer_id' => $house->owner_id,
                    'amount_paid' => $allocate,
                    'amount_wajib' => $allocate,
                    'amount_sukarela' => 0,
                    'method' => 'manual',
                    'status' => 'verified',
                    'verified_at' => now(),
                    'payment_date' => $paymentDate,
                    'notes' => $request->notes ?: null,
                ]);

                $lastAllocatedDue = $due;

                $totalPaidWajib = $existingPaidWajib + $allocate;
                $due->update(['status' => $totalPaidWajib >= $due->amount ? 'paid' : 'unpaid']);
            }

            // Sisa setelah semua due yang dipilih lunas → sukarela di due terakhir
            if ($remaining > 0 && $lastAllocatedDue) {
                $lastPayment = Payment::where('due_id', $lastAllocatedDue->id)
                    ->where('method', 'manual')
                    ->first();

                if ($lastPayment) {
                    $lastPayment->update([
                        'amount_paid' => $lastPayment->amount_paid + $remaining,
                        'amount_sukarela' => $remaining,
                    ]);
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Gagal menyimpan pembayaran: ' . $e->getMessage());
        }

        $count = $selectedDues->count();
        return back()->with('success', "Pembayaran {$count} bulan berhasil dicatat untuk rumah {$house->blok}/{$house->nomor}.");
    }

    /**
     * Build reminder message for a house with all unpaid dues up to cutoff date.
     * Cutoff: tanggal 5 setiap bulan — bulan berjalan dianggap jatuh tempo setelah tanggal 5.
     */
    private function buildReminderMessage(House $house, int $year): ?array
    {
        $owner = $house->owner;
        if (!$owner) return null;

        // Tentukan bulan cutoff: jika tanggal >= 5, bulan ini termasuk; jika < 5, sampai bulan lalu
        $today = Carbon::today();
        if ($today->year == $year) {
            $cutoffMonth = $today->day >= 5 ? $today->month : $today->month - 1;
        } else if ($today->year > $year) {
            $cutoffMonth = 12; // Tahun lalu, semua bulan
        } else {
            $cutoffMonth = 0; // Tahun depan, belum ada yang jatuh tempo
        }

        if ($cutoffMonth < 1) return null;

        $cutoffDate = Carbon::create($year, $cutoffMonth, 1)->endOfMonth();

        // Ambil semua tagihan belum lunas sampai bulan cutoff (dengan payments untuk hitung sisa)
        $unpaidDues = Due::with('payments')
            ->where('house_id', $house->id)
            ->whereIn('status', ['unpaid', 'overdue'])
            ->whereYear('period', $year)
            ->where('period', '<=', $cutoffDate)
            ->orderBy('period', 'asc')
            ->get();

        if ($unpaidDues->isEmpty()) return null;

        // Build detail per bulan — hitung sisa (tagihan - sudah dibayar verified)
        $details = [];
        $totalAmount = 0;
        foreach ($unpaidDues as $due) {
            $paidAmount = $due->payments->where('status', 'verified')->sum('amount_wajib');
            $remaining = max(0, $due->amount - $paidAmount);
            if ($remaining <= 0) continue;

            $monthName = Carbon::parse($due->period)->translatedFormat('F');
            $remainingStr = "Rp " . number_format($remaining, 0, ',', '.');

            if ($paidAmount > 0) {
                $details[] = "• *{$monthName}*: {$remainingStr} (sisa)";
            } else {
                $details[] = "• *{$monthName}*: {$remainingStr}";
            }
            $totalAmount += $remaining;
        }

        if (empty($details)) return null;

        $totalStr = "Rp " . number_format($totalAmount, 0, ',', '.');
        $detailText = implode("\n", $details);
        $bulanCount = count($unpaidDues);

        $message = "Assalamu'alaikum Bapak/Ibu {$owner->name},\n\n"
            . "Kami menginformasikan tagihan iuran RT 44 tahun {$year} untuk rumah {$house->blok}/{$house->nomor} yang belum lunas.\n\n"
            . "📌 *Rincian Tagihan ({$bulanCount} bulan):*\n"
            . "{$detailText}\n\n"
            . "💰 *Total: {$totalStr}*\n\n"
            . "Mohon untuk segera melakukan pembayaran. Bagi Bapak/Ibu yang ingin berpartisipasi lebih melalui dana sukarela, kami sangat mengapresiasi dukungan tersebut untuk pengembangan lingkungan kita bersama. ✅\n\n"
            . "Terima kasih atas partisipasi dan kerja samanya. 🙏\n\n"
            . "Salam,\n"
            . "*Ketua RT 44*";

        return [
            'message' => $message,
            'unpaid_count' => $bulanCount,
            'total_amount' => $totalAmount,
        ];
    }

    public function previewReminder(Request $request, House $house)
    {
        $request->validate(['year' => 'required|integer']);

        $result = $this->buildReminderMessage($house, $request->year);

        if (!$result) {
            return response()->json([
                'message' => null,
                'error' => 'Semua iuran sudah lunas atau belum jatuh tempo.',
            ]);
        }

        return response()->json([
            'message' => $result['message'],
            'unpaid_count' => $result['unpaid_count'],
            'total_amount' => $result['total_amount'],
        ]);
    }

    public function sendReminder(Request $request, House $house)
    {
        $request->validate([
            'year' => 'required|integer',
        ]);

        $year = $request->year;
        $owner = $house->owner;

        if (!$owner || !$owner->phone_number) {
            return back()->with('error', 'Nomor HP pemilik rumah ' . $house->blok . '/' . $house->nomor . ' belum terdaftar.');
        }

        $result = $this->buildReminderMessage($house, $year);

        if (!$result) {
            return back()->with('error', 'Semua iuran untuk tahun ' . $year . ' sudah lunas atau belum jatuh tempo.');
        }

        $fonnte = new FonnteService();
        $sendResult = $fonnte->send($owner->phone_number, $result['message']);

        if ($sendResult['success']) {
            return back()->with('success', 'Reminder WA berhasil dikirim ke ' . $owner->name);
        }

        return back()->with('error', $sendResult['message']);
    }
}
