<?php

namespace App\Services\AI;

use App\Models\BookingPolicy;
use App\Models\Service;
use App\Models\Product;
use App\Support\Tenancy\TenantContext;
use App\Models\Staff;
use App\Services\Booking\AppointmentAvailabilityService;
use Throwable;

class BusinessToolRegistry
{
    public function __construct(
        private readonly BusinessIntentRouter $intents,
        private readonly AppointmentAvailabilityService $availability,
    )
    {
    }

    /**
     * Execute only explicitly allowlisted, read-only business tools.
     *
     * @param  mixed  $arguments
     */
    public function execute(string $tool, mixed $arguments, string $locale): BusinessIntentResult
    {
        if (! is_array($arguments)) {
            return $this->notHandled('invalid_tool_arguments');
        }

        return match ($tool) {
            'list_products' => $arguments === [] && in_array(app(TenantContext::class)->tenant()->business_type, ['retail', 'restaurant'], true)
                ? $this->intents->route('products', $locale)
                : $this->notHandled('unsupported_business_catalog'),
            'search_products' => $this->searchProducts($arguments, $locale),
            'list_services' => $arguments === [] && $this->supportsServiceBusiness()
                ? $this->intents->route('services', $locale)
                : $this->notHandled('unsupported_service_catalog'),
            'search_services' => $this->searchServices($arguments, $locale),
            'get_business_hours' => $this->businessHours($arguments, $locale),
            'get_business_contact' => $arguments === []
                ? $this->intents->route('contact details', $locale)
                : $this->notHandled('invalid_tool_arguments'),
            'get_booking_policy' => $arguments === []
                ? $this->bookingPolicy($locale)
                : $this->notHandled('invalid_tool_arguments'),
            'list_available_tables' => $this->availableRestaurantTables($arguments, $locale),
            'list_available_slots' => $this->availableSlots($arguments, $locale),
            default => $this->notHandled('unknown_tool'),
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    /**
     * @param  array<string, mixed>  $arguments
     */
    private function searchProducts(array $arguments, string $locale): BusinessIntentResult
    {
        if (! in_array(app(TenantContext::class)->tenant()->business_type, ['retail', 'restaurant'], true)) {
            return $this->notHandled('unsupported_business_catalog');
        }

        if (array_keys($arguments) !== ['query']
            || ! is_string($arguments['query'])
            || mb_strlen(trim($arguments['query'])) < 2
            || mb_strlen(trim($arguments['query'])) > 100) {
            return $this->notHandled('invalid_tool_arguments');
        }

        $term = mb_strtolower(trim($arguments['query']));
        $escaped = addcslashes($term, '%_\\');
        $products = Product::query()->where('active', true)
            ->where(function ($query) use ($escaped): void {
                $pattern = '%'.$escaped.'%';
                $query->whereRaw('LOWER(name) LIKE ?', [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(sku, '')) LIKE ?", [$pattern])
                    ->orWhereRaw("LOWER(COALESCE(category, '')) LIKE ?", [$pattern]);
            })
            ->orderBy('name')->limit(5)->get();

        if ($products->isEmpty()) {
            return $this->notHandled('product_not_found');
        }

        $language = str_starts_with(mb_strtolower(str_replace('_', '-', $locale)), 'ur-latn')
            ? 'roman'
            : (str_starts_with(mb_strtolower($locale), 'ur') ? 'ur' : 'en');
        $heading = match ($language) {
            'ur' => 'متعلقہ مصنوعات:',
            'roman' => 'Milti julti products:',
            default => 'Matching products:',
        };
        $lines = [$heading];
        foreach ($products as $product) {
            $line = $product->name.' — '.$product->price_amount.' '.$product->currency;
            if ($product->track_inventory && $product->stock_quantity !== null) {
                $stock = (int) $product->stock_quantity;
                $line .= $stock > 0 ? ' · '.$stock.' in stock' : ' · out of stock';
            }
            $lines[] = $line;
        }

        return new BusinessIntentResult('answered', implode("\n", $lines), 'product_search');
    }

    private function searchServices(array $arguments, string $locale): BusinessIntentResult
    {
        if (! $this->supportsServiceBusiness()) {
            return $this->notHandled('unsupported_service_catalog');
        }

        if (array_keys($arguments) !== ['query']
            || ! is_string($arguments['query'])
            || mb_strlen(trim($arguments['query'])) < 2
            || mb_strlen(trim($arguments['query'])) > 100) {
            return $this->notHandled('invalid_tool_arguments');
        }

        $term = trim($arguments['query']);
        $escaped = addcslashes($term, '%_\\');
        $services = Service::query()
            ->where('active', true)
            ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($escaped).'%'])
            ->orderBy('name')
            ->limit(5)
            ->get(['name', 'price_amount', 'currency', 'duration_minutes']);

        if ($services->isEmpty()) {
            return $this->notHandled('service_not_found');
        }

        $language = str_starts_with(mb_strtolower(str_replace('_', '-', $locale)), 'ur-latn')
            ? 'roman'
            : (str_starts_with(mb_strtolower($locale), 'ur') ? 'ur' : 'en');
        $heading = match ($language) {
            'ur' => 'متعلقہ خدمات یہ ہیں:',
            'roman' => 'Milti julti services yeh hain:',
            default => 'Matching services:',
        };
        $minuteLabel = match ($language) {
            'ur' => 'منٹ',
            'roman' => 'minute',
            default => 'minutes',
        };

        $lines = [$heading];
        foreach ($services as $service) {
            $lines[] = $service->name.' — '.$service->price_amount.' '.$service->currency
                .' ('.$service->duration_minutes.' '.$minuteLabel.')';
        }

        return new BusinessIntentResult('answered', implode("\n", $lines), 'service_search');
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function businessHours(array $arguments, string $locale): BusinessIntentResult
    {
        if (array_keys($arguments) !== ['period']
            || ! is_string($arguments['period'])
            || ! in_array($arguments['period'], ['today', 'tomorrow', 'week'], true)) {
            return $this->notHandled('invalid_tool_arguments');
        }

        $message = match ($arguments['period']) {
            'today' => 'business hours today',
            'tomorrow' => 'business hours tomorrow',
            default => 'business hours',
        };

        return $this->intents->route($message, $locale);
    }


    private function bookingPolicy(string $locale): BusinessIntentResult
    {
        if (! in_array(app(TenantContext::class)->tenant()->business_type, ['salon_beauty', 'professional_services', 'clinic', 'restaurant'], true)) {
            return $this->notHandled('unsupported_booking_policy');
        }

        $policy = BookingPolicy::query()->first();
        $minimumNotice = $policy?->minimum_notice_minutes ?? 60;
        $bookingHorizon = $policy?->booking_horizon_days ?? 60;
        $slotInterval = $policy?->slot_interval_minutes ?? 15;

        $language = str_starts_with(mb_strtolower(str_replace('_', '-', $locale)), 'ur-latn')
            ? 'roman'
            : (str_starts_with(mb_strtolower($locale), 'ur') ? 'ur' : 'en');

        $answer = match ($language) {
            'ur' => "بکنگ کے اصول: کم از کم پیشگی اطلاع {$minimumNotice} منٹ ہے، بکنگ {$bookingHorizon} دن پہلے تک کی جا سکتی ہے، اور دستیاب اوقات {$slotInterval} منٹ کے وقفے سے ہوتے ہیں۔",
            'roman' => "Booking ke qawaid: kam az kam {$minimumNotice} minute pehle booking zaroori hai, booking {$bookingHorizon} din pehle tak ki ja sakti hai, aur slots {$slotInterval} minute ke waqfay se hain.",
            default => "Booking policy: please book at least {$minimumNotice} minutes ahead. Appointments can be booked up to {$bookingHorizon} days in advance, with slots offered every {$slotInterval} minutes.",
        };

        return new BusinessIntentResult('answered', $answer, 'booking_policy');
    }


    /**
     * @param  array<string, mixed>  $arguments
     */
    private function availableSlots(array $arguments, string $locale): BusinessIntentResult
    {
        if (! $this->supportsServiceBusiness()) {
            return $this->notHandled('unsupported_appointment_availability');
        }

        $keys = array_keys($arguments);
        sort($keys);
        if (! in_array($keys, [['date', 'service_name'], ['date', 'service_name', 'staff_name']], true)
            || ! is_string($arguments['service_name'] ?? null)
            || mb_strlen(trim($arguments['service_name'])) < 2
            || mb_strlen(trim($arguments['service_name'])) > 100
            || ! is_string($arguments['date'] ?? null)
            || preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $arguments['date']) !== 1
            || (array_key_exists('staff_name', $arguments)
                && (! is_string($arguments['staff_name'])
                    || mb_strlen(trim($arguments['staff_name'])) < 2
                    || mb_strlen(trim($arguments['staff_name'])) > 100))) {
            return $this->notHandled('invalid_tool_arguments');
        }

        $services = Service::query()
            ->where('active', true)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($arguments['service_name']))])
            ->limit(2)
            ->get();

        if ($services->count() !== 1) {
            return $this->notHandled('service_not_found_or_ambiguous');
        }

        $staffId = null;
        if (isset($arguments['staff_name'])) {
            $staff = Staff::query()
                ->where('active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($arguments['staff_name']))])
                ->limit(2)
                ->get();

            if ($staff->count() !== 1) {
                return $this->notHandled('staff_not_found_or_ambiguous');
            }

            $staffId = $staff->first()->id;
        }

        try {
            $slots = $this->availability->availableSlots(
                $services->first()->id,
                $arguments['date'],
                $staffId,
            );
        } catch (Throwable) {
            return $this->notHandled('availability_unavailable');
        }

        $language = str_starts_with(mb_strtolower(str_replace('_', '-', $locale)), 'ur-latn')
            ? 'roman'
            : (str_starts_with(mb_strtolower($locale), 'ur') ? 'ur' : 'en');

        if ($slots === []) {
            $answer = match ($language) {
                'ur' => $arguments['date'].' کے لیے کوئی دستیاب وقت نہیں ملا۔ براہِ کرم کوئی اور تاریخ منتخب کریں۔',
                'roman' => $arguments['date'].' ke liye koi available time nahi mila. Barah-e-karam doosri tareekh dein.',
                default => 'No appointment times are available for '.$arguments['date'].'. Please choose another date.',
            };

            return new BusinessIntentResult('answered', $answer, 'available_slots');
        }

        $slots = array_slice($slots, 0, 6);
        $heading = match ($language) {
            'ur' => $arguments['date'].' کے لیے دستیاب اوقات:',
            'roman' => $arguments['date'].' ke liye available times:',
            default => 'Available appointment times for '.$arguments['date'].':',
        };
        $lines = [$heading];

        foreach ($slots as $slot) {
            $lines[] = $slot['local_start'].' — '.$slot['staff_name'];
        }

        if (! ($slots[0]['calendar_checked'] ?? false)) {
            $lines[] = match ($language) {
                'ur' => 'نوٹ: Google Calendar منسلک نہیں ہے؛ اوقات کاروبار اور عملے کے مقررہ شیڈول کے مطابق ہیں۔',
                'roman' => 'Note: Google Calendar connected nahi; times workspace aur staff schedules ke mutabiq hain.',
                default => 'Note: Google Calendar is not connected; times reflect configured business and staff schedules only.',
            };
        }

        $timezone = $slots[0]['timezone'] ?? null;
        if (is_string($timezone) && $timezone !== '') {
            $lines[] = match ($language) {
                'ur' => 'ٹائم زون: '.$timezone,
                'roman' => 'Time zone: '.$timezone,
                default => 'Time zone: '.$timezone,
            };
        }

        return new BusinessIntentResult('answered', implode("\n", $lines), 'available_slots');
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function availableRestaurantTables(array $arguments, string $locale): BusinessIntentResult
    {
        if (app(TenantContext::class)->tenant()->business_type !== 'restaurant') {
            return $this->notHandled('unsupported_restaurant_availability');
        }

        $keys = array_keys($arguments);
        sort($keys);
        if ($keys !== ['local_datetime', 'party_size']
            || ! is_string($arguments['local_datetime'] ?? null)
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', $arguments['local_datetime']) !== 1
            || ! is_int($arguments['party_size'] ?? null)
            || $arguments['party_size'] < 1
            || $arguments['party_size'] > 50) {
            return $this->notHandled('invalid_restaurant_availability_arguments');
        }

        try {
            $tables = app(\App\Services\Restaurant\RestaurantReservationService::class)
                ->availableTables($arguments['local_datetime'], $arguments['party_size']);
        } catch (\Illuminate\Validation\ValidationException) {
            return new BusinessIntentResult(
                'answered',
                'I cannot verify table availability for that date and time right now. The restaurant team can check it for you.',
                'table_availability_unverified',
            );
        }

        $language = str_starts_with(mb_strtolower(str_replace('_', '-', $locale)), 'ur-latn')
            ? 'roman'
            : (str_starts_with(mb_strtolower($locale), 'ur') ? 'ur' : 'en');

        if ($tables === []) {
            $answer = match ($language) {
                'ur' => 'اس وقت اس تعداد کے مہمانوں کے لیے کوئی مناسب میز دستیاب نہیں۔ براہِ کرم دوسرا وقت آزمائیں یا ٹیم سے رابطہ کریں۔',
                'roman' => 'Is waqt itnay guests ke liye koi munasib table available nahi. Doosra time try karein ya team se rabta karein.',
                default => 'No suitable table is currently available for that party size and time. Please try another time or contact the team.',
            };

            return new BusinessIntentResult('answered', $answer, 'table_availability');
        }

        $lines = [match ($language) {
            'ur' => 'اس وقت دستیاب میزیں:',
            'roman' => 'Is waqt available tables:',
            default => 'Tables currently available:',
        }];
        foreach ($tables as $table) {
            $lines[] = $table['name'].' — '.$table['capacity'].' seats';
        }
        $lines[] = match ($language) {
            'ur' => 'یہ صرف دستیابی کی جانچ ہے، بکنگ نہیں۔ درخواست کے لیے “book a table” بھیجیں۔',
            'roman' => 'Yeh sirf availability check hai, booking nahi. Request ke liye “book a table” bhejein.',
            default => 'This is an availability check only, not a reservation. Send “book a table” to request one.',
        };

        return new BusinessIntentResult('answered', implode("\n", $lines), 'table_availability');
    }


    private function supportsServiceBusiness(): bool
    {
        return in_array(app(TenantContext::class)->tenant()->business_type, ['salon_beauty', 'professional_services', 'clinic'], true);
    }

    private function notHandled(string $reason): BusinessIntentResult
    {
        return new BusinessIntentResult('not_handled', null, $reason);
    }
}
