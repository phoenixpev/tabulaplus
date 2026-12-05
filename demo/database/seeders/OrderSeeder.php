<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

class OrderSeeder extends Seeder
{
    /**
     * Seed 60 realistic, deterministic-friendly orders across all statuses and categories.
     */
    public function run(): void
    {
        $customers = [
            ['Alice Mercer', 'alice.mercer@northwind.io'],
            ['Benjamin Soto', 'benjamin.soto@acmeware.com'],
            ['Clara Lindqvist', 'clara@fjordstudio.se'],
            ['David Okafor', 'd.okafor@harborlabs.dev'],
            ['Elena Rostova', 'elena.rostova@vervecloud.net'],
            ['Franklin Park', 'fpark@oakridge-office.com'],
            ['Grace Chen', 'grace.chen@lumina.org'],
            ['Henry Alverez', 'halverez@summitbuild.co'],
            ['Iris Kovács', 'iris.kovacs@danubetech.eu'],
            ['Julian Brooks', 'j.brooks@crestline.io'],
            ['Kira Takahashi', 'kira@kurogane.jp'],
            ['Liam O\'Connor', 'liam.oconnor@emeraldops.ie'],
            ['Maya Patel', 'maya.patel@zenithworks.com'],
            ['Noah Goldstein', 'noah@beaconanalytics.ai'],
            ['Olivia Vance', 'olivia.vance@atelierdesk.com'],
            ['Priya Nair', 'priya.nair@solstice.dev'],
            ['Quinn Morales', 'quinn@cascadefurnishings.com'],
            ['Rafael Mendes', 'rafael.mendes@atlaslogistics.br'],
            ['Sofia Rossi', 'sofia.rossi@modenadesign.it'],
            ['Thomas Wright', 'twright@ironcladsec.com'],
        ];

        $categories = OrderCategory::cases();
        $statuses = OrderStatus::cases();
        $anchor = CarbonImmutable::create(2026, 12, 4, 18, 0, 0, 'UTC');
        $existingNumbers = Order::query()->pluck('order_number')->flip();

        for ($i = 0; $i < 60; $i++) {
            $orderNumber = sprintf('ORD-2026-%04d', $i + 1);

            if ($existingNumbers->has($orderNumber)) {
                continue;
            }

            [$name, $email] = $customers[$i % count($customers)];
            $category = $categories[$i % count($categories)];
            // Offset status stride so every (status, category) pair is covered evenly.
            $status = $statuses[($i + intdiv($i, count($categories))) % count($statuses)];
            $itemsCount = (($i * 3) % 10) + 1;
            $basePriceCents = match ($category) {
                OrderCategory::Electronics => 24500,
                OrderCategory::Software => 14900,
                OrderCategory::Furniture => 38000,
                OrderCategory::Services => 29500,
            };
            $amountCents = $basePriceCents * $itemsCount + (($i * 1375) % 9500);

            Order::factory()->create([
                'order_number' => $orderNumber,
                'customer_name' => $name,
                'customer_email' => $email,
                'category' => $category,
                'status' => $status,
                'items_count' => $itemsCount,
                'amount_cents' => $amountCents,
                'ordered_at' => $anchor->subHours($i * 29 + ($i % 7) * 3),
            ]);
        }
    }
}
