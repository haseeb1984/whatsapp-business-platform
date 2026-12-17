<?php

namespace App\Services\AI;

use App\Models\BusinessHoliday;
use App\Models\BusinessHour;
use App\Services\BusinessHours\BusinessHoursCalendar;
use App\Models\BusinessProfile;
use App\Models\Product;
use App\Models\Service;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

class BusinessIntentRouter
{
    public function route(string $message, string $locale): BusinessIntentResult
    {
        $message = mb_strtolower(trim($message));
        $locale = mb_strtolower(str_replace('_', '-', $locale));
        $language = str_starts_with($locale, 'ur-latn') ? 'roman' : (str_starts_with($locale, 'ur') ? 'ur' : 'en');

        if ($message === '' || ($language === 'en' && ! str_starts_with($locale, 'en'))) {
            return new BusinessIntentResult('not_handled');
        }

        if ($this->matches($message, [
            '/\b(price|pricing|cost|fee|fees|how much|rate|charges|price list|rate list|total charges)\b/u',
            '/\b(kitna|kitni|kitne|kitnay|qeemat|keemat|daam|paisay|paise|charges|rate|lagat|kitna charge|kitni fees|kitne paise|qeematain)\b/u',
            '/\b(kitnay ka|kitnay ki|kitne ka|kitne ki|qeemat kya|price kya|rate kya|charges kitne|rate list kya|price list kya)\b/u',
            '/(قیمت|قیمتیں|کتنے|کتنی|فیس|چارجز|دام|لاگت)/u',
        ])) {
            return in_array(app(TenantContext::class)->tenant()->business_type, ['retail', 'restaurant'], true)
                ? $this->products(true, $language)
                : $this->services(true, $language);
        }

        if ($this->matches($message, [
            '/\b(service|services|offer|provide|menu|treatment|what do you do|service list)\b/u',
            '/\b(kya services|konsi service|kaun si service|konsi services|kon kon si|kya kya|services hain|kya offer|aap kya kya|kya kya provide|kya kya available|kaun kaun si services|konsay treatments|services ki list)\b/u',
            '/(سروس|سروسز|خدمات|کون سی سہولت|کون سی سروسز|کون کون سی سروسز|کیا سروسز ہیں|کیا کیا کرتے|کون کون سی خدمات|کیا کیا دستیاب)/u',
        ])) {
            return in_array(app(TenantContext::class)->tenant()->business_type, ['retail', 'restaurant'], true)
                ? $this->products(false, $language)
                : $this->services(false, $language);
        }

        if (in_array(app(TenantContext::class)->tenant()->business_type, ['retail', 'restaurant'], true)
            && $this->matches($message, [
                '/\b(product|products|item|items|catalog|catalogue|menu|stock|inventory|sell|selling)\b/u',
                '/\\b(kya milta|kya available|kya hai aap ke paas|kya becht|kon se items|kya kya products|konsay products|kya available hai)\\b/u',
                '/(مصنوعات|پروڈکٹس|اشیاء|مینو|اسٹاک|انوینٹری)/u',
            ])) {
            return $this->products(false, $language);
        }

        if ($this->matches($message, [
            '/\b(open|opening|hours|timing|timings|close|closing|working hours|what time|until what time)\b/u',
            '/\b(kab khult|kab band|khulay|khule|band hot|timing|timings kya|kis waqt|kab open|kab close|auqat|waqt|kab tak khulay|kab tak band|kitnay bajay|kitne baje|subah kitne|shaam kitne|aaj open|kal open)\b/u',
            '/(اوقات|ٹائمنگ|کھلے|کھلتے|کب کھلتے|کب بند ہوتے|کس وقت|بند|وقت|کاروباری اوقات|کتنے بجے|کب تک کھلے|کب تک بند)/u',
        ])) {
            return $this->hours($message, $language);
        }

        if ($this->matches($message, [
            '/\b(address|location|where are you|directions|contact|phone|email|website|share location|share address)\b/u',
            '/\b(pata|kahan|kidhar|rabta|raabta|phone number|phone no|number kya|contact number|whatsapp number|address|location|location share|address share|number share|rabta kaise|contact kaise)\b/u',
            '/(پتہ|کہاں|رابطہ|رابطہ نمبر|نمبر کیا|واٹس ایپ نمبر|فون|ای میل|ویب سائٹ|لوکیشن|مقام|پتہ بھیجیں|نمبر بھیجیں)/u',
        ])) {
            return $this->contact($language);
        }

        return new BusinessIntentResult('not_handled');
    }

    private function matches(string $message, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return true;
            }
        }

        return false;
    }


    private function products(bool $includePrices, string $language): BusinessIntentResult
    {
        $products = Product::query()->where('active', true)->orderBy('name')->limit(12)->get();
        if ($products->isEmpty()) {
            return new BusinessIntentResult('not_handled', null, 'products_not_configured');
        }

        $isRestaurant = app(TenantContext::class)->tenant()->business_type === 'restaurant';
        $heading = match ($language) {
            'ur' => $isRestaurant
                ? ($includePrices ? 'ہمارے موجودہ مینو آئٹمز اور قیمتیں:' : 'ہمارے دستیاب مینو آئٹمز:')
                : ($includePrices ? 'ہماری موجودہ مصنوعات اور قیمتیں:' : 'ہماری دستیاب مصنوعات:'),
            'roman' => $isRestaurant
                ? ($includePrices ? 'Hamari mojooda menu items aur qeematain:' : 'Hamari available menu items:')
                : ($includePrices ? 'Hamari mojooda products aur qeematain:' : 'Hamari available products:'),
            default => $isRestaurant
                ? ($includePrices ? 'Our current menu items and prices:' : 'Our available menu items:')
                : ($includePrices ? 'Our current products and prices:' : 'Our available products:'),
        };
        $lines = [$heading];

        foreach ($products as $product) {
            $line = $product->name;
            if ($product->category) {
                $line .= ' · '.$product->category;
            }
            if ($includePrices) {
                $line .= ' — '.$product->price_amount.' '.$product->currency;
            }
            if ($product->track_inventory && $product->stock_quantity !== null) {
                $stock = (int) $product->stock_quantity;
                $line .= $stock > 0
                    ? ' · '.$this->copy($language, $stock.' in stock', 'اسٹاک میں '.$stock, 'stock mein '.$stock)
                    : ' · '.$this->copy($language, 'out of stock', 'اسٹاک ختم', 'stock khatam');
            }
            $lines[] = $line;
        }

        return new BusinessIntentResult('answered', implode("\n", $lines), $includePrices ? 'product_pricing' : 'product_catalog');
    }

    private function services(bool $includePrices, string $language): BusinessIntentResult
    {
        $services = Service::query()->where('active', true)->orderBy('name')->limit(12)->get();
        if ($services->isEmpty()) {
            return new BusinessIntentResult('not_handled', null, 'services_not_configured');
        }

        $lines = [$this->copy($language,
            $includePrices ? 'Here are our current services and prices:' : 'Here are the services we currently offer:',
            $includePrices ? 'ہماری موجودہ خدمات اور قیمتیں یہ ہیں:' : 'ہماری دستیاب خدمات یہ ہیں:',
            $includePrices ? 'Hamari mojooda services aur qeematain yeh hain:' : 'Hamari dastiyab services yeh hain:'
        )];

        foreach ($services as $service) {
            $line = $service->name;
            if ($includePrices) {
                $line .= ' — '.$service->price_amount.' '.$service->currency;
            }
            $line .= ' ('.$service->duration_minutes.' '.$this->copy($language, 'minutes', 'منٹ', 'minute').')';
            $lines[] = $line;
        }

        return new BusinessIntentResult('answered', implode("\n", $lines), $includePrices ? 'service_pricing' : 'service_catalog');
    }

    private function hours(string $message, string $language): BusinessIntentResult
    {
        $timezone = app(TenantContext::class)->tenant()->timezone ?: 'UTC';
        $today = CarbonImmutable::now($timezone);
        $isToday = $this->matches($message, ['/\\b(today|now|currently|right now|aaj|aj)\\b/u', '/(آج|ابھی)/u']);
        $isTomorrow = $this->matches($message, ['/\\b(tomorrow|kal)\\b/u', '/(کل)/u']);
        $calendar = app(BusinessHoursCalendar::class);

        if ($isToday || $isTomorrow) {
            $date = $isTomorrow ? $today->addDay() : $today;
            $label = $this->copy($language, $isTomorrow ? 'Tomorrow' : 'Today', $isTomorrow ? 'کل' : 'آج', $isTomorrow ? 'Kal' : 'Aaj');
            $holidays = BusinessHoliday::query()->where(function ($query) use ($date): void {
                $query->whereDate('date', $date->toDateString())
                    ->orWhere(fn ($recurring) => $recurring->where('recurs_annually', true)->whereMonth('date', $date->month)->whereDay('date', $date->day));
            })->orderBy('created_at')->orderBy('id')->get();

            if ($holidays->contains(fn (BusinessHoliday $entry): bool => $entry->is_closed)) {
                $names = $holidays->where('is_closed', true)->pluck('name')->filter()->unique()->implode(', ');
                $suffix = $names !== '' ? $this->copy($language, ' for '.$names, '، '.$names.' کی وجہ سے', '، '.$names.' ki wajah se') : '';
                return new BusinessIntentResult('answered', $this->copy($language, 'We are closed '.mb_strtolower($label).$suffix.'.', $label.' چھٹی ہے'.$suffix.'۔', $label.' chhutti hai'.$suffix.'.'), $isTomorrow ? 'tomorrow_hours' : 'today_hours');
            }

            $windows = [];
            $specialHours = $holidays->filter(fn (BusinessHoliday $entry): bool => ! $entry->is_closed && $entry->opens_at && $entry->closes_at);
            if ($specialHours->isNotEmpty()) {
                foreach ($specialHours as $holiday) $windows[] = $calendar->window($date->startOfDay(), (string) $holiday->opens_at, (string) $holiday->closes_at);
            } else {
                $windows = $calendar->windowsForDate($date->startOfDay());
            }

            if ($windows === []) {
                $configured = BusinessHour::query()->exists();
                if (! $configured) return new BusinessIntentResult('not_handled', null, 'business_hours_not_configured');
                return new BusinessIntentResult('answered', $this->copy($language, 'We are closed '.$label.'.', $label.' ہم بند ہیں۔', $label.' hum band hain.'), $isTomorrow ? 'tomorrow_hours' : 'today_hours');
            }

            $formatted = array_map(function (array $window) use ($language): string {
                $separator = match ($language) {
                    'roman' => ' se ',
                    'ur' => ' سے ',
                    default => '–',
                };
                $nextDay = $window['opens_at']->toDateString() !== $window['closes_at']->toDateString();
                $nextDayLabel = $nextDay ? match ($language) {
                    'roman' => ' (aglay din)',
                    'ur' => ' (اگلے دن)',
                    default => ' (+1 day)',
                } : '';
                return $window['opens_at']->format('H:i').$separator.$window['closes_at']->format('H:i').($language === 'roman' ? ' tak' : ($language === 'ur' ? ' تک' : '')).$nextDayLabel;
            }, $windows);
            $hoursText = implode(', ', $formatted);
            if ($isTomorrow) {
                return new BusinessIntentResult('answered', $this->copy($language, 'Tomorrow’s hours are '.$hoursText.' '.$timezone.'.', 'کل ہمارے اوقات '.$hoursText.' ہیں۔ ٹائم زون: '.$timezone.'۔', 'Kal hamaray auqat '.$hoursText.' hain. Timezone: '.$timezone.'.'), 'tomorrow_hours');
            }

            $currentlyOpen = collect($windows)->contains(fn (array $window): bool => $today->greaterThanOrEqualTo($window['opens_at']) && $today->lessThan($window['closes_at']));
            $state = $currentlyOpen
                ? $this->copy($language, 'currently open', 'اس وقت کھلے ہیں', 'is waqt khulay hain')
                : $this->copy($language, 'currently closed', 'اس وقت بند ہیں', 'is waqt band hain');
            return new BusinessIntentResult('answered', $this->copy(
                $language,
                'Today’s hours are '.$hoursText.' '.$timezone.'. We are '.$state.'.',
                'آج ہمارے اوقات '.$hoursText.' ہیں۔ ہم '.$state.'۔',
                'Aaj hamaray auqat '.$hoursText.' hain. Hum '.$state.'.',
            ), 'today_hours');
        }

        $weeklyHours = BusinessHour::query()->orderBy('weekday')->orderBy('interval_index')->get()->groupBy('weekday');
        if ($weeklyHours->isEmpty()) return new BusinessIntentResult('not_handled', null, 'business_hours_not_configured');

        $days = match ($language) {
            'ur' => ['پیر', 'منگل', 'بدھ', 'جمعرات', 'جمعہ', 'ہفتہ', 'اتوار'],
            'roman' => ['Peer', 'Mangal', 'Budh', 'Jumeraat', 'Jumma', 'Hafta', 'Itwaar'],
            default => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
        };
        $lines = [$this->copy($language, 'Our regular business hours are:', 'ہمارے معمول کے کاروباری اوقات یہ ہیں:', 'Hamaaray mamool ke auqat yeh hain:')];
        for ($weekday = 0; $weekday < 7; $weekday++) {
            $rows = $weeklyHours->get($weekday, collect());
            $day = $days[$weekday] ?? 'Day '.$weekday;
            if ($rows->isEmpty()) {
                $value = $this->copy($language, 'Not configured', 'متعین نہیں', 'Set nahin');
            } elseif ($rows->first()->is_closed) {
                $value = $this->copy($language, 'Closed', 'بند', 'Band');
            } else {
                $value = $rows->map(fn (BusinessHour $hour): string => substr((string) $hour->opens_at, 0, 5).'–'.substr((string) $hour->closes_at, 0, 5).(substr((string) $hour->closes_at, 0, 5) <= substr((string) $hour->opens_at, 0, 5) ? ' (+1 day)' : ''))->implode(', ');
            }
            $lines[] = $day.': '.$value;
        }
        $lines[] = $this->copy($language, 'Timezone: '.$timezone.'.', 'ٹائم زون: '.$timezone.'۔', 'Timezone: '.$timezone.'.');
        return new BusinessIntentResult('answered', implode("\n", $lines), 'weekly_hours');
    }

    private function contact(string $language): BusinessIntentResult
    {
        $profile = BusinessProfile::query()->first();
        if (! $profile) {
            return new BusinessIntentResult('not_handled', null, 'business_contact_not_configured');
        }

        $labels = match ($language) {
            'ur' => ['Address' => 'پتہ', 'Phone' => 'فون', 'Email' => 'ای میل', 'Website' => 'ویب سائٹ'],
            'roman' => ['Address' => 'Pata', 'Phone' => 'Phone', 'Email' => 'Email', 'Website' => 'Website'],
            default => ['Address' => 'Address', 'Phone' => 'Phone', 'Email' => 'Email', 'Website' => 'Website'],
        };

        $lines = [];
        foreach ([
            'Address' => $profile->address,
            'Phone' => $profile->phone,
            'Email' => $profile->email,
            'Website' => $profile->website,
        ] as $key => $value) {
            if (is_string($value) && trim($value) !== '') {
                $lines[] = $labels[$key].': '.$value;
            }
        }

        if ($lines === []) {
            return new BusinessIntentResult('not_handled', null, 'business_contact_not_configured');
        }

        return new BusinessIntentResult('answered', implode("\n", $lines), 'business_contact');
    }

    private function copy(string $language, string $english, string $urdu, string $roman): string
    {
        return match ($language) {
            'ur' => $urdu,
            'roman' => $roman,
            default => $english,
        };
    }
}
