<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\AccountManager;
use App\Models\CatalogCategory;
use App\Models\CatalogLabel;
use App\Models\CatalogSubcategory;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAttachment;
use App\Models\OrderComment;
use App\Models\OrderNote;
use App\Models\Product;
use App\Models\ShipmentProfile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DemoRelationshipsSeeder extends Seeder
{
    public function run(): void
    {
        if (
            Order::withTrashed()->count() === 0
            || Customer::withTrashed()->count() === 0
            || Product::query()->count() === 0
        ) {
            $this->call(DemoShowcaseSeeder::class);

            return;
        }

        DB::transaction(function (): void {
            $this->seedAccountManagers();
            $this->seedLabelsAndCategories();
            $this->seedOrderRelations();
            $this->seedOrderNotes();
        });
    }

    private function seedAccountManagers(): void
    {
        $firstNames = ['Elena', 'Marcus', 'Priya', 'Lucas', 'Nadia', 'Hannah', 'Victor', 'Claire', 'Owen', 'Mei', 'Sofia', 'David'];
        $lastNames = ['Vance', 'Sterling', 'Patel', 'Mercer', 'Lindqvist', 'Kowalski', 'Chen', 'Moreau', 'Santos', 'Nakamura'];
        $regions = ['North America', 'Europe', 'APAC', 'LATAM'];

        $customers = Customer::withTrashed()
            ->with('team')
            ->orderBy('id')
            ->get();

        foreach ($customers as $idx => $customer) {
            $first = $firstNames[$idx % count($firstNames)];
            $last = $lastNames[intdiv($idx, count($firstNames)) % count($lastNames)];
            $region = $customer->team?->region ?? $regions[$idx % count($regions)];

            AccountManager::query()->firstOrCreate(
                ['customer_id' => $customer->id],
                [
                    'name' => "{$first} {$last}",
                    'region' => $region,
                    'email' => sprintf('manager-%03d@tabula.test', $idx + 1),
                    'is_vip_handler' => $idx % 4 === 0,
                ],
            );
        }
    }

    private function seedLabelsAndCategories(): void
    {
        $labelDefs = [
            ['name' => 'Express SLA', 'slug' => 'express-sla', 'color' => 'amber'],
            ['name' => 'Customs Hold', 'slug' => 'customs-hold', 'color' => 'rose'],
            ['name' => 'VIP Account', 'slug' => 'vip-account', 'color' => 'indigo'],
            ['name' => 'Fragile Handling', 'slug' => 'fragile-handling', 'color' => 'orange'],
            ['name' => 'Audit Check', 'slug' => 'audit-check', 'color' => 'emerald'],
            ['name' => 'Partner Sync', 'slug' => 'partner-sync', 'color' => 'sky'],
        ];

        foreach ($labelDefs as $def) {
            CatalogLabel::query()->firstOrCreate(
                ['slug' => $def['slug']],
                ['name' => $def['name'], 'color' => $def['color']],
            );
        }

        $hierarchy = [
            'Electronics' => ['Phones', 'Laptops', 'Audio'],
            'Home' => ['Lighting', 'Furniture', 'Decor'],
            'Office' => ['Desks', 'Chairs', 'Storage'],
            'Outdoor' => ['Gear', 'Apparel', 'Tools'],
        ];

        $categories = [];

        foreach ($hierarchy as $categoryName => $subNames) {
            $category = CatalogCategory::query()->firstOrCreate(
                ['slug' => Str::slug($categoryName)],
                ['name' => $categoryName],
            );
            $categories[] = $category;

            $subIds = [];

            foreach ($subNames as $subName) {
                $sub = CatalogSubcategory::query()->firstOrCreate(
                    ['slug' => Str::slug($subName)],
                    ['name' => $subName],
                );
                $subIds[] = $sub->id;
            }

            if ($category->subcategories()->count() === 0) {
                $category->subcategories()->syncWithoutDetaching($subIds);
            }
        }

        $products = Product::query()->with('categories')->orderBy('id')->get();
        $categoryCount = count($categories);

        foreach ($products as $idx => $product) {
            if ($product->categories->isNotEmpty()) {
                continue;
            }

            $primaryCat = $categories[$idx % $categoryCount];
            $attachIds = [$primaryCat->id];

            if ($idx % 3 === 0) {
                $secondaryCat = $categories[($idx + 1) % $categoryCount];
                $attachIds[] = $secondaryCat->id;
            }

            $product->categories()->syncWithoutDetaching(array_values(array_unique($attachIds)));
        }

        $productsWithCategories = Product::query()
            ->with(['categories.subcategories', 'subcategories'])
            ->orderBy('id')
            ->get();

        foreach ($productsWithCategories as $idx => $product) {
            if ($product->subcategories->isNotEmpty()) {
                continue;
            }

            $attachedCategories = $product->categories->sortBy('id')->values();

            if ($attachedCategories->isEmpty()) {
                continue;
            }

            $subIdsToAttach = [];

            if ($attachedCategories->count() >= 2) {
                foreach ($attachedCategories as $cIdx => $category) {
                    $catSubs = $category->subcategories->sortBy('id')->values();
                    $takeCount = min(2, $catSubs->count());

                    for ($s = 0; $s < $takeCount; $s++) {
                        $subIdsToAttach[] = $catSubs[($idx + $cIdx + $s) % $catSubs->count()]->id;
                    }
                }
            } else {
                $category = $attachedCategories->first();
                $catSubs = $category->subcategories->sortBy('id')->values();

                if ($catSubs->isNotEmpty()) {
                    $targetCount = $idx % 2 === 1 && $idx % 5 === 0
                        ? min(3, $catSubs->count())
                        : ($idx % 2 === 1 ? 1 : min(2, $catSubs->count()));

                    for ($s = 0; $s < $targetCount; $s++) {
                        $subIdsToAttach[] = $catSubs[($idx + $s) % $catSubs->count()]->id;
                    }
                }
            }

            if ($subIdsToAttach !== []) {
                $product->subcategories()->syncWithoutDetaching(array_values(array_unique($subIdsToAttach)));
            }
        }
    }

    private function seedOrderRelations(): void
    {
        $roles = ['primary', 'secondary', 'ops', 'compliance'];
        $carriers = ['UPS', 'FedEx', 'DHL', 'USPS'];
        $carrierCodes = ['UPS', 'FDX', 'DHL', 'USP'];
        $docLabels = ['Packing Slip', 'Commercial Invoice', 'Customs Form', 'Delivery POD'];
        $authors = ['Alex Mercer', 'Jordan Taylor', 'Dispatch Desk', 'Quality Assurance'];
        $commentBodies = [
            'Verified dock manifest and pallet weight',
            'Carrier handoff window confirmed with hub',
            'Customs clearance packet checked by operations',
        ];

        $labels = CatalogLabel::query()->orderBy('id')->get();
        $labelCount = $labels->count();

        $orders = Order::withTrashed()
            ->with(['tags', 'comments'])
            ->orderBy('id')
            ->get();

        foreach ($orders as $idx => $order) {
            foreach ($order->tags as $tIdx => $tag) {
                if ($tag->pivot?->role === null) {
                    $order->tags()->updateExistingPivot($tag->id, [
                        'role' => $roles[($idx + $tIdx) % count($roles)],
                    ]);
                }
            }

            // Omit ~30% of ShipmentProfile records so HasOne::createIfMissing() is testable live.
            if ($idx % 10 < 7) {
                ShipmentProfile::query()->firstOrCreate(
                    ['order_id' => $order->id],
                    [
                        'carrier' => $carriers[$idx % count($carriers)],
                        'tracking_code' => sprintf('TRK-%s-%06d', $carrierCodes[$idx % count($carrierCodes)], 100000 + $idx * 73),
                        'estimated_delivery_at' => $order->ordered_at->addDays(3 + ($idx % 5))->toDateString(),
                        'signature_required' => $idx % 3 === 0,
                    ],
                );
            }

            // Omit ~30% of OrderAttachment records so MorphOne::createIfMissing() is testable live.
            if (($idx + 3) % 10 < 7) {
                OrderAttachment::query()->firstOrCreate(
                    [
                        'attachable_type' => Order::class,
                        'attachable_id' => $order->id,
                    ],
                    [
                        'label' => $docLabels[$idx % count($docLabels)].' #'.($idx + 1),
                        'url' => sprintf('https://files.tabula.test/orders/%s/doc-%d.pdf', strtolower($order->order_number), $idx + 1),
                        'is_public' => $idx % 2 === 0,
                    ],
                );
            }

            if ($order->comments->isEmpty()) {
                $commentTotal = ($idx % 3) + 1;

                for ($c = 0; $c < $commentTotal; $c++) {
                    OrderComment::query()->create([
                        'commentable_type' => Order::class,
                        'commentable_id' => $order->id,
                        'author_name' => $authors[($idx + $c) % count($authors)],
                        'body' => $commentBodies[($idx + $c) % count($commentBodies)]." ({$order->order_number})",
                    ]);
                }
            }

            $hasMorphLabels = DB::table('catalog_labelables')
                ->where('labelable_type', Order::class)
                ->where('labelable_id', $order->id)
                ->exists();

            if (! $hasMorphLabels && $labelCount > 0) {
                $attachCount = ($idx % 3) + 1;
                $pivotPayload = [];

                for ($l = 0; $l < $attachCount; $l++) {
                    $label = $labels[($idx + $l * 2) % $labelCount];
                    $pivotPayload[$label->id] = [
                        'priority' => (($idx + $l) % 5) + 1,
                    ];
                }

                $order->morphLabels()->syncWithoutDetaching($pivotPayload);
            }
        }
    }

    private function seedOrderNotes(): void
    {
        $activeOrders = Order::query()
            ->whereHas('customer')
            ->orderBy('id')
            ->get();

        $activeCustomers = Customer::query()
            ->orderBy('id')
            ->get();

        if ($activeOrders->isEmpty() || $activeCustomers->isEmpty()) {
            return;
        }

        for ($n = 0; $n < 60; $n++) {
            $isOrderTarget = $n % 2 === 0;
            $title = sprintf('Note-%03d: %s', $n + 1, $isOrderTarget ? 'Order Check' : 'Customer Check');

            if ($isOrderTarget) {
                $order = $activeOrders[($n * 3) % $activeOrders->count()];
                $notableType = Order::class;
                $notableId = $order->id;
                $body = "Operational verification note for {$order->order_number}.";
            } else {
                $customer = $activeCustomers[($n * 2) % $activeCustomers->count()];
                $notableType = Customer::class;
                $notableId = $customer->id;
                $body = "Account review note for {$customer->company}.";
            }

            OrderNote::query()->firstOrCreate(
                ['title' => $title],
                [
                    'notable_type' => $notableType,
                    'notable_id' => $notableId,
                    'body' => $body,
                ],
            );
        }
    }
}
