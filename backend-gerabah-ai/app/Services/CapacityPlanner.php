<?php

namespace App\Services;

use App\Models\Order;
use App\Models\ProductionCapacity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Perencana kapasitas bengkel.
 *
 * Dipakai bersama oleh dashboard admin dan bot WhatsApp supaya angka yang
 * dilihat Pak Darno sama dengan jadwal yang dijanjikan ke pelanggan.
 */
class CapacityPlanner
{
    /**
     * Satu hari kerja bengkel dipakai sebagai pembagi estimasi waktu pengerjaan.
     */
    public const WORK_MINUTES_PER_DAY = 480;

    /**
     * Seberapa jauh jadwal ke depan boleh dicari saat mengalokasikan pesanan.
     */
    public const HORIZON_DAYS = 30;

    /**
     * Ringkasan kapasitas harian per kelompok perajin.
     *
     * @return array<int, array<string, mixed>>
     */
    public function summary(): array
    {
        $usedCore = $this->activeUnits('core_team_units');
        $usedNeighbor = $this->activeUnits('neighbor_units');

        return ProductionCapacity::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(function (ProductionCapacity $capacity) use ($usedCore, $usedNeighbor): array {
                $isNeighbor = $capacity->group_code === 'neighbor_network';
                $used = $isNeighbor ? $usedNeighbor : $usedCore;
                $daily = (int) $capacity->daily_capacity_units;

                return [
                    'id' => $capacity->id,
                    'group_code' => $capacity->group_code,
                    'group_name' => $capacity->group_name,
                    'worker_count' => $capacity->worker_count,
                    'daily_capacity_units' => $daily,
                    'used_units' => $used,
                    'used_percent' => $daily > 0 ? min(100, (int) round($used / $daily * 100)) : 0,
                    'free_units' => max(0, $daily - $used),
                ];
            })
            ->all();
    }

    /**
     * Rencana alokasi satu pesanan baru.
     *
     * Kapasitas hari ini diisi lebih dulu, lalu sisa pesanan dilanjutkan pada
     * hari-hari berikutnya. Pembagian tim inti dan perajin tetangga dihitung per
     * hari sehingga pesanan besar tetap mendapat jadwal yang masuk akal.
     *
     * Tanggal selesai diambil dari yang paling akhir antara:
     * 1. hari terakhir yang masih kebagian slot kapasitas, dan
     * 2. durasi kerajinan (jumlah unit × menit/unit ÷ total jam kerja per hari),
     * supaya pesanan banyak tidak dijadwalkan terlalu optimistis.
     *
     * @return array<string, mixed>
     */
    public function plan(int $quantity, int $minutesPerUnit): array
    {
        $quantity = max(1, $quantity);
        $minutesPerUnit = max(1, $minutesPerUnit);
        $coreCapacity = $this->totalCapacity(false);
        $neighborCapacity = $this->totalCapacity(true);
        $committed = $this->committedOrders();
        $start = today();

        $remaining = $quantity;
        $core = 0;
        $neighbor = 0;
        $daysNeeded = 0;
        $lastDay = null;

        for ($offset = 0; $offset < self::HORIZON_DAYS && $remaining > 0; $offset++) {
            $day = $start->copy()->addDays($offset);
            [$usedCore, $usedNeighbor] = $this->committedFor($committed, $day);

            $takeCore = min($remaining, max(0, $coreCapacity - $usedCore));
            $remaining -= $takeCore;
            $core += $takeCore;

            $takeNeighbor = min($remaining, max(0, $neighborCapacity - $usedNeighbor));
            $remaining -= $takeNeighbor;
            $neighbor += $takeNeighbor;

            if ($takeCore + $takeNeighbor > 0) {
                $daysNeeded++;
                $lastDay = $day;
            }
        }

        $scheduled = $remaining === 0;
        $slotDays = max(1, $daysNeeded);

        // Durasi kerajinan nyata: total menit pengerjaan dibagi jumlah perajin yang
        // benar-benar turun tangan (tim inti + tetangga jalan paralel). Dipakai
        // sebagai batas bawah kedua supaya tanggal selesai tidak terlalu optimistis.
        $engagedWorkers = $this->engagedWorkers($core, $neighbor);
        $craftDays = max(1, (int) ceil($quantity * $minutesPerUnit / ($engagedWorkers * self::WORK_MINUTES_PER_DAY)));

        $effectiveDays = max($slotDays, $craftDays);
        $finish = $scheduled
            ? $start->copy()->addDays($effectiveDays - 1)
            : $start->copy()->addDays(self::HORIZON_DAYS);

        return [
            'quantity' => $quantity,
            'core' => $core,
            'neighbor' => $neighbor,
            'core_capacity' => $coreCapacity,
            'neighbor_capacity' => $neighborCapacity,
            'core_available_today' => max(0, $coreCapacity - $this->activeUnits('core_team_units')),
            'neighbor_available_today' => max(0, $neighborCapacity - $this->activeUnits('neighbor_units')),
            'scheduled' => $scheduled,
            'uses_neighbor' => $neighbor > 0,
            'work_days' => $effectiveDays,
            'slot_days' => $slotDays,
            'craft_days' => $craftDays,
            'engaged_workers' => $engagedWorkers,
            'days_used' => $effectiveDays,
            'start_date' => $start,
            'finish_date' => $finish,
            'unscheduled_units' => $remaining,
        ];
    }

    /**
     * Kalimat penjelasan pembagian tim untuk balasan bot.
     *
     * @param  array<string, mixed>  $plan
     */
    public function splitNote(array $plan): string
    {
        if (! $plan['scheduled']) {
            return 'Slot kapasitas saat ini penuh; Pak Darno akan mengonfirmasi jadwal secara manual.';
        }

        $note = $plan['uses_neighbor']
            ? "Dibagi ke tim inti {$plan['core']} unit dan perajin tetangga {$plan['neighbor']} unit."
            : "Dikerjakan tim inti sebanyak {$plan['core']} unit.";

        if ($plan['days_used'] > 1) {
            $note .= " Bertahap {$plan['days_used']} hari kerja";
            $note .= $plan['craft_days'] > $plan['slot_days']
                ? ' (mengikuti lama pengerjaan tiap unit).'
                : ' (mengikuti ketersediaan slot).';
        }

        return $note.' Slot mulai '.$plan['start_date']->format('d-m-Y').'.';
    }

    /**
     * Total kapasitas harian tim inti atau jaringan perajin tetangga.
     */
    public function totalCapacity(bool $neighbor = false): int
    {
        return (int) ProductionCapacity::query()
            ->where('is_active', true)
            ->when(
                $neighbor,
                fn ($query) => $query->where('group_code', 'neighbor_network'),
                fn ($query) => $query->where('group_code', '!=', 'neighbor_network'),
            )
            ->sum('daily_capacity_units');
    }

    /**
     * Jumlah perajin yang turun tangan untuk porsi tertentu, dihitung dari
     * proporsi unit yang dikerjakan tiap kelompok terhadap kapasitas hariannya.
     */
    public function engagedWorkers(int $coreUnits, int $neighborUnits): int
    {
        $workers = 0;

        foreach (ProductionCapacity::query()->where('is_active', true)->get() as $capacity) {
            $isNeighbor = $capacity->group_code === 'neighbor_network';
            $units = $isNeighbor ? $neighborUnits : $coreUnits;
            $daily = (int) $capacity->daily_capacity_units;

            if ($units <= 0 || $daily <= 0) {
                continue;
            }

            $share = min(1, $units / $daily);
            $workers += (int) max(1, ceil($capacity->worker_count * $share));
        }

        return max(1, $workers);
    }

    /**
     * Sisa slot hari ini untuk satu kelompok kerja.
     */
    public function availableToday(bool $neighbor = false): int
    {
        return max(0, $this->totalCapacity($neighbor) - $this->activeUnits($neighbor ? 'neighbor_units' : 'core_team_units'));
    }

    /**
     * Jumlah unit dari pesanan aktif yang menempati slot hari ini.
     */
    public function activeUnits(string $column): int
    {
        return (int) Order::query()
            ->whereIn('status', Order::ACTIVE_STATUSES)
            ->whereDate('start_date', '<=', today())
            ->whereDate('estimated_finish_date', '>=', today())
            ->sum($column);
    }

    /**
     * Jumlah pesanan per status untuk rekap singkat.
     *
     * @return array<string, int>
     */
    public function countsByStatus(): array
    {
        $counts = Order::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return [
            'pending' => (int) ($counts['pending'] ?? 0),
            'menunggu_dp' => (int) ($counts['menunggu_dp'] ?? 0),
            'in_progress' => (int) ($counts['in_progress'] ?? 0),
            'completed' => (int) ($counts['completed'] ?? 0),
            'rejected' => (int) ($counts['rejected'] ?? 0),
        ];
    }

    /**
     * Daftar pesanan aktif terdekat yang perlu dikonfirmasi atau dikerjakan.
     *
     * @return array<int, array<string, mixed>>
     */
    public function upcoming(int $limit = 5, ?string $status = null): array
    {
        return Order::query()
            ->when(
                $status,
                fn ($query) => $query->where('status', $status),
                fn ($query) => $query->whereIn('status', Order::ACTIVE_STATUSES),
            )
            ->orderByRaw('estimated_finish_date is null')
            ->orderBy('estimated_finish_date')
            ->limit($limit)
            ->get()
            ->map(fn (Order $order): array => [
                'order_code' => $order->order_code,
                'customer_name' => $order->customer_name,
                'status' => $order->status,
                'payment_status' => $order->payment_status,
                'quantity' => (int) $order->quantity,
                'core_units' => (int) $order->core_team_units,
                'neighbor_units' => (int) $order->neighbor_units,
                'finish_date' => $order->estimated_finish_date instanceof Carbon
                    ? $order->estimated_finish_date->format('d-m-Y')
                    : null,
            ])
            ->all();
    }

    /**
     * Semua pesanan aktif yang menempati slot, dimuat sekali untuk perhitungan per hari.
     *
     * @return Collection<int, Order>
     */
    private function committedOrders()
    {
        return Order::query()
            ->whereIn('status', Order::ACTIVE_STATUSES)
            ->whereNotNull('start_date')
            ->get(['start_date', 'estimated_finish_date', 'core_team_units', 'neighbor_units']);
    }

    /**
     * Unit tim inti dan unit tetangga yang sudah terpakai pada satu tanggal.
     *
     * @param  Collection<int, Order>  $orders
     * @return array{0: int, 1: int}
     */
    private function committedFor($orders, Carbon $day): array
    {
        $core = 0;
        $neighbor = 0;

        foreach ($orders as $order) {
            $start = $order->start_date;
            $finish = $order->estimated_finish_date;

            if (! $start instanceof Carbon || $start->greaterThan($day)) {
                continue;
            }

            if ($finish instanceof Carbon && $finish->lessThan($day)) {
                continue;
            }

            $core += (int) $order->core_team_units;
            $neighbor += (int) $order->neighbor_units;
        }

        return [$core, $neighbor];
    }
}
