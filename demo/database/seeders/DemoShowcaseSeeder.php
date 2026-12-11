<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\InvoiceStatus;
use App\Enums\OrderCategory;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DemoShowcaseSeeder extends Seeder
{
    private const SEED_VALUE = 20260101;

    public function run(): void
    {
        // Collect any leftover Faker\Generator instances from prior tests before seeding,
        // because Faker\Generator::__destruct() resets global mt_srand().
        gc_collect_cycles();
        fake()->seed(self::SEED_VALUE);
        mt_srand(self::SEED_VALUE);
        fake()->unique(true);

        $anchor = CarbonImmutable::create(2026, 12, 4, 18, 0, 0, 'UTC');

        DB::transaction(function () use ($anchor): void {
            $teams = $this->seedTeams();
            $users = $this->seedUsers($teams, $anchor);
            $customers = $this->seedCustomers($teams, $anchor);
            $products = $this->seedProducts();
            $tags = $this->seedTags();

            $hadShowcaseAuditLogs = Order::withTrashed()
                ->where('order_number', 'ORD-2026-0250')
                ->exists()
                && AuditLog::query()->count() >= 300;

            $orders = $this->seedOrdersAndItems($customers, $products, $tags, $anchor);
            $this->seedInvoices($orders);

            if (! $hadShowcaseAuditLogs) {
                $this->seedAuditLogs($orders, $users, $anchor);
            }
        });

        $this->call(DemoRelationshipsSeeder::class);
        $this->call(DemoPlanningAndGovernanceSeeder::class);
        $this->call(DemoAuditAnalyticsSeeder::class);
    }

    /**
     * @return list<Team>
     */
    private function seedTeams(): array
    {
        $definitions = [
            ['name' => 'North America', 'slug' => 'north-america', 'region' => 'North America'],
            ['name' => 'Europe', 'slug' => 'europe', 'region' => 'Europe'],
            ['name' => 'APAC', 'slug' => 'apac', 'region' => 'APAC'],
            ['name' => 'LATAM', 'slug' => 'latam', 'region' => 'LATAM'],
        ];

        $teams = [];
        foreach ($definitions as $definition) {
            $teams[] = Team::query()->firstOrCreate(
                ['slug' => $definition['slug']],
                [
                    'name' => $definition['name'],
                    'region' => $definition['region'],
                ],
            );
        }

        return $teams;
    }

    /**
     * @param  list<Team>  $teams
     * @return list<User>
     */
    private function seedUsers(array $teams, CarbonImmutable $anchor): array
    {
        $password = Hash::make('password');

        $definitions = [
            [
                'name' => 'Alex Mercer',
                'email' => 'admin@tabula.test',
                'role' => UserRole::Admin,
                'team_id' => $teams[0]->id,
            ],
            [
                'name' => 'Jordan Taylor',
                'email' => 'manager@tabula.test',
                'role' => UserRole::Manager,
                'team_id' => $teams[0]->id,
            ],
            [
                'name' => 'Sam Rivera',
                'email' => 'viewer@tabula.test',
                'role' => UserRole::Viewer,
                'team_id' => $teams[1]->id,
            ],
        ];

        $users = [];
        foreach ($definitions as $definition) {
            $users[] = User::query()->firstOrCreate(
                ['email' => $definition['email']],
                [
                    'name' => $definition['name'],
                    'email_verified_at' => $anchor,
                    'password' => $password,
                    'role' => $definition['role'],
                    'team_id' => $definition['team_id'],
                ],
            );
        }

        return $users;
    }

    /**
     * @param  list<Team>  $teams
     * @return list<Customer>
     */
    private function seedCustomers(array $teams, CarbonImmutable $anchor): array
    {
        $geoByRegion = [
            'North America' => [
                ['United States', 37.7749, -122.4194, 'US'],
                ['United States', 40.7128, -74.0060, 'US'],
                ['Canada', 43.6532, -79.3832, 'CA'],
            ],
            'Europe' => [
                ['Germany', 52.5200, 13.4050, 'DE'],
                ['United Kingdom', 51.5074, -0.1278, 'GB'],
                ['France', 48.8566, 2.3522, 'FR'],
            ],
            'APAC' => [
                ['Japan', 35.6762, 139.6503, 'JP'],
                ['Singapore', 1.3521, 103.8198, 'SG'],
                ['Australia', -33.8688, 151.2093, 'AU'],
            ],
            'LATAM' => [
                ['Brazil', -23.5505, -46.6333, 'BR'],
                ['Mexico', 19.4326, -99.1332, 'MX'],
                ['Chile', -33.4489, -70.6693, 'CL'],
            ],
        ];

        $customers = [];

        for ($i = 0; $i < 60; $i++) {
            $team = $teams[$i % count($teams)];
            $geoOptions = $geoByRegion[$team->region];
            [$country, $baseLat, $baseLng, $countryCode] = $geoOptions[$i % count($geoOptions)];

            $name = fake()->name();
            $email = sprintf('customer-%03d@tabula-demo.test', $i + 1);
            $company = fake()->company();
            $avatarUrl = $i % 4 === 0
                ? null
                : sprintf('/images/demo/avatar-%d.svg', ($i % 8) + 1);
            $taxId = sprintf('%s-%02d-%06d', $countryCode, 10 + ($i % 89), 100000 + $i * 137);
            $latitude = round($baseLat + fake()->randomFloat(4, -1.8, 1.8), 7);
            $longitude = round($baseLng + fake()->randomFloat(4, -1.8, 1.8), 7);
            $isDeleted = $i >= 56;

            $customer = Customer::withTrashed()->firstOrCreate(
                ['email' => $email],
                [
                    'team_id' => $team->id,
                    'name' => $name,
                    'company' => $company,
                    'avatar_url' => $avatarUrl,
                    'tax_id' => $taxId,
                    'country' => $country,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'deleted_at' => $isDeleted ? $anchor->subDays($i - 55) : null,
                ],
            );

            $customers[] = $customer;
        }

        return $customers;
    }

    /**
     * @return list<Product>
     */
    private function seedProducts(): array
    {
        $categories = OrderCategory::values();
        $currencies = ['USD', 'EUR', 'JPY', 'KWD'];
        $tiers = ['core', 'pro', 'enterprise'];
        $products = [];

        for ($i = 0; $i < 40; $i++) {
            $sku = sprintf('SKU-%04d', $i + 1);
            $category = $categories[$i % count($categories)];
            $currency = $currencies[$i % count($currencies)];
            $maxStock = 50 + (($i * 15) % 200);
            $stockQty = $i % 10 === 0 ? 0 : (($i * 19 + 7) % ($maxStock + 1));

            $unitPriceCents = match ($currency) {
                'JPY' => (1800 + ($i * 750)),
                'KWD' => (12500 + ($i * 3500)),
                default => (2900 + ($i * 2150)),
            };

            $products[] = Product::query()->firstOrCreate(
                ['sku' => $sku],
                [
                    'name' => ucwords(fake()->words(3, true)),
                    'category' => $category,
                    'unit_price_cents' => $unitPriceCents,
                    'currency' => $currency,
                    'stock_qty' => $stockQty,
                    'max_stock' => $maxStock,
                    'is_active' => $i % 9 !== 0,
                    'attributes' => [
                        'tier' => $tiers[$i % count($tiers)],
                        'weight_kg' => round(fake()->randomFloat(2, 0.25, 32.0), 2),
                        'warranty_months' => [12, 24, 36][$i % 3],
                    ],
                    'sort_order' => $i + 1,
                ],
            );
        }

        return $products;
    }

    /**
     * @return list<Tag>
     */
    private function seedTags(): array
    {
        $definitions = [
            ['VIP', 'vip', 'amber'],
            ['Urgent', 'urgent', 'rose'],
            ['Enterprise', 'enterprise', 'indigo'],
            ['Renewal', 'renewal', 'emerald'],
            ['Manual Review', 'manual-review', 'orange'],
            ['Cross-Border', 'cross-border', 'sky'],
            ['Tax Exempt', 'tax-exempt', 'slate'],
            ['Custom Build', 'custom-build', 'violet'],
            ['Fragile', 'fragile', 'red'],
            ['Wholesale', 'wholesale', 'teal'],
            ['SLA 24h', 'sla-24h', 'cyan'],
            ['Backorder', 'backorder', 'yellow'],
            ['Gift Wrap', 'gift-wrap', 'pink'],
            ['Direct Ship', 'direct-ship', 'blue'],
            ['Recurring', 'recurring', 'lime'],
            ['Partner', 'partner', 'purple'],
        ];

        $tags = [];
        foreach ($definitions as [$name, $slug, $color]) {
            $tags[] = Tag::query()->firstOrCreate(
                ['slug' => $slug],
                [
                    'name' => $name,
                    'color' => $color,
                ],
            );
        }

        return $tags;
    }

    /**
     * @param  list<Customer>  $customers
     * @param  list<Product>  $products
     * @param  list<Tag>  $tags
     * @return list<Order>
     */
    private function seedOrdersAndItems(
        array $customers,
        array $products,
        array $tags,
        CarbonImmutable $anchor,
    ): array {
        $activeCustomers = array_values(array_filter(
            $customers,
            static fn (Customer $customer): bool => ! $customer->trashed(),
        ));

        $categories = OrderCategory::cases();
        $statuses = OrderStatus::cases();
        $currencies = ['USD', 'USD', 'EUR', 'JPY', 'KWD'];
        $priorityTiers = ['standard', 'express', 'vip'];
        $channels = ['web', 'api', 'sales', 'partner'];
        $warehouseByTeamRegion = [
            'North America' => 'us-east-1',
            'Europe' => 'eu-central-1',
            'APAC' => 'ap-northeast-1',
            'LATAM' => 'sa-east-1',
        ];

        // 83*2 + 84*3 + 83*4 = 750 exact items across 250 orders (2-4 items per order).
        $itemCounts = array_merge(
            array_fill(0, 83, 2),
            array_fill(0, 84, 3),
            array_fill(0, 83, 4),
        );
        for ($j = count($itemCounts) - 1; $j > 0; $j--) {
            $k = mt_rand(0, $j);
            [$itemCounts[$j], $itemCounts[$k]] = [$itemCounts[$k], $itemCounts[$j]];
        }

        $orders = [];
        $now = $anchor;

        for ($i = 0; $i < 250; $i++) {
            $orderNumber = sprintf('ORD-2026-%04d', $i + 1);
            $customer = $activeCustomers[$i % count($activeCustomers)];
            $category = $categories[$i % count($categories)];
            $status = $statuses[($i + intdiv($i, count($categories))) % count($statuses)];
            $currency = $currencies[$i % count($currencies)];
            $orderedAt = match (true) {
                $i < 6 => CarbonImmutable::create(2027, 1, 4 + ($i * 4), 10 + ($i % 6), 0, 0, 'UTC'),
                $i < 12 => CarbonImmutable::create(2026, 12, 8 + (($i - 6) * 4), 10 + ($i % 6), 0, 0, 'UTC'),
                default => $anchor->subHours(($i - 12) * 11 + (($i - 12) % 5) * 2),
            };

            $shippedAt = match ($status) {
                OrderStatus::Completed => $orderedAt->addHours(8 + ($i % 48)),
                OrderStatus::Processing => $i % 2 === 0 ? $orderedAt->addHours(12 + ($i % 24)) : null,
                OrderStatus::Pending, OrderStatus::Cancelled => null,
            };

            $notes = $i % 3 === 0 ? null : fake()->sentence(8);
            $teamRegion = $customer->team?->region ?? 'North America';
            $metadata = [
                'priority_tier' => $priorityTiers[($i + mt_rand(0, 2)) % count($priorityTiers)],
                'channel' => $channels[($i + mt_rand(0, 3)) % count($channels)],
                'warehouse' => $warehouseByTeamRegion[$teamRegion] ?? 'us-east-1',
            ];

            $lineCount = $itemCounts[$i];
            $itemPayloads = [];
            $itemsCount = 0;
            $amountCents = 0;

            for ($lineIdx = 0; $lineIdx < $lineCount; $lineIdx++) {
                $product = $products[($i * 3 + $lineIdx * 7) % count($products)];
                $qty = (($i + $lineIdx) % 4) + 1;
                $unitPriceCents = match ($currency) {
                    'JPY' => (int) max(100, round($product->unit_price_cents * 1.5)),
                    'KWD' => (int) max(500, round($product->unit_price_cents * 3.1)),
                    'EUR' => (int) max(100, round($product->unit_price_cents * 0.92)),
                    default => $product->unit_price_cents,
                };

                $itemsCount += $qty;
                $amountCents += $qty * $unitPriceCents;

                $itemPayloads[] = [
                    'product_id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'quantity' => $qty,
                    'unit_price_cents' => $unitPriceCents,
                    'currency' => $currency,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $isDeleted = $i >= 238;

            $order = Order::withTrashed()->firstOrCreate(
                ['order_number' => $orderNumber],
                [
                    'team_id' => $customer->team_id,
                    'customer_id' => $customer->id,
                    'customer_name' => $customer->name,
                    'customer_email' => $customer->email,
                    'category' => $category,
                    'status' => $status,
                    'items_count' => $itemsCount,
                    'amount_cents' => $amountCents,
                    'currency' => $currency,
                    'ordered_at' => $orderedAt,
                    'shipped_at' => $shippedAt,
                    'notes' => $notes,
                    'metadata' => $metadata,
                    'sort_order' => $i + 1,
                    'deleted_at' => $isDeleted ? $orderedAt->addDays(2) : null,
                ],
            );

            if ($order->wasRecentlyCreated) {
                $rowsToInsert = array_map(
                    static fn (array $item): array => [
                        'order_id' => $order->id,
                        ...$item,
                    ],
                    $itemPayloads,
                );
                OrderItem::query()->insert($rowsToInsert);

                $tagCount = match ($i % 6) {
                    0 => 0,
                    1 => 1,
                    2, 5 => 2,
                    3 => 3,
                    4 => 4,
                };

                if ($tagCount > 0) {
                    $pivotIds = [];
                    for ($t = 0; $t < $tagCount; $t++) {
                        $pivotIds[] = $tags[($i + $t * 3) % count($tags)]->id;
                    }
                    $order->tags()->syncWithoutDetaching(array_values(array_unique($pivotIds)));
                }
            }

            $orders[] = $order;
        }

        return $orders;
    }

    /**
     * @param  list<Order>  $orders
     */
    private function seedInvoices(array $orders): void
    {
        $statuses = InvoiceStatus::cases();

        for ($i = 0; $i < 180; $i++) {
            $order = $orders[$i];
            $invoiceNumber = sprintf('INV-2026-%04d', $i + 1);
            $status = $statuses[$i % count($statuses)];
            $issuedAt = $order->ordered_at->addHours(2);
            $dueAt = $issuedAt->addDays(30);
            $paidAt = $status === InvoiceStatus::Paid
                ? $issuedAt->addDays(($i % 14) + 1)
                : null;

            Invoice::query()->firstOrCreate(
                ['invoice_number' => $invoiceNumber],
                [
                    'order_id' => $order->id,
                    'customer_id' => $order->customer_id,
                    'status' => $status,
                    'amount_cents' => $order->amount_cents,
                    'currency' => $order->currency,
                    'issued_at' => $issuedAt,
                    'due_at' => $dueAt,
                    'paid_at' => $paidAt,
                ],
            );
        }
    }

    /**
     * @param  list<Order>  $orders
     * @param  list<User>  $users
     */
    private function seedAuditLogs(array $orders, array $users, CarbonImmutable $anchor): void
    {
        $events = [
            'order.created',
            'order.status_updated',
            'order.shipped',
            'order.exported',
            'order.bulk_updated',
            'customer.tax_id_revealed',
            'view.locked',
            'system.scheduled_prune',
        ];

        $rows = [];
        for ($i = 0; $i < 300; $i++) {
            $event = $events[$i % count($events)];
            $isSystemEntry = $i % 15 === 0;
            $order = $i % 20 === 0 ? null : $orders[$i % count($orders)];
            $user = $isSystemEntry ? null : $users[$i % count($users)];
            $actorName = $user?->name ?? 'System Scheduler';

            $description = match ($event) {
                'order.created' => sprintf('Created order %s for fulfillment.', $order?->order_number ?? 'batch'),
                'order.status_updated' => sprintf('Updated status on %s.', $order?->order_number ?? 'order'),
                'order.shipped' => sprintf('Dispatched shipment for %s.', $order?->order_number ?? 'order'),
                'order.exported' => 'Generated CSV/XLSX table export.',
                'order.bulk_updated' => 'Executed bulk cohort update.',
                'customer.tax_id_revealed' => 'Revealed masked customer tax identifier.',
                'view.locked' => 'Locked shared team saved view configuration.',
                'system.scheduled_prune' => 'Pruned expired temporary export artifacts.',
            };

            $rows[] = [
                'order_id' => $order?->id,
                'user_id' => $user?->id,
                'event' => $event,
                'actor_name' => $actorName,
                'description' => $description,
                'context' => json_encode([
                    'sequence' => $i + 1,
                    'source' => $isSystemEntry ? 'scheduler' : 'demo-ui',
                    'ip' => $isSystemEntry ? '127.0.0.1' : sprintf('10.24.0.%d', ($i % 200) + 1),
                ], JSON_THROW_ON_ERROR),
                'created_at' => $anchor->subMinutes($i * 45),
            ];
        }

        AuditLog::query()->insert($rows);
    }
}
