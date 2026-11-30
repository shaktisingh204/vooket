<?php

namespace App\Support\Geography;

/**
 * Canonical district lists per state.
 *
 * A dropdown that shows only the few districts that happened to be typed on a
 * zone leaves admins stuck when they add the first zone in a district they
 * have not used before. Seeding the official list lets them pick instead of
 * having to type it in and risk a spelling drift from an existing row.
 */
class IndiaDistricts
{
    /**
     * @return array<string, list<string>> state name -> list of districts
     */
    public static function all(): array
    {
        return [
            'Odisha' => [
                'Angul', 'Balangir', 'Baleswar', 'Bargarh', 'Bhadrak', 'Boudh',
                'Cuttack', 'Deogarh', 'Dhenkanal', 'Gajapati', 'Ganjam',
                'Jagatsinghpur', 'Jajpur', 'Jharsuguda', 'Kalahandi', 'Kandhamal',
                'Kendrapara', 'Kendujhar', 'Khordha', 'Koraput', 'Malkangiri',
                'Mayurbhanj', 'Nabarangpur', 'Nayagarh', 'Nuapada', 'Puri',
                'Rayagada', 'Sambalpur', 'Subarnapur', 'Sundargarh',
            ],
            'Rajasthan' => [
                'Ajmer', 'Alwar', 'Banswara', 'Baran', 'Barmer', 'Bharatpur',
                'Bhilwara', 'Bikaner', 'Bundi', 'Chittorgarh', 'Churu', 'Dausa',
                'Dholpur', 'Dungarpur', 'Hanumangarh', 'Jaipur', 'Jaisalmer',
                'Jalore', 'Jhalawar', 'Jhunjhunu', 'Jodhpur', 'Karauli', 'Kota',
                'Nagaur', 'Pali', 'Pratapgarh', 'Rajsamand', 'Sawai Madhopur',
                'Sikar', 'Sirohi', 'Sri Ganganagar', 'Tonk', 'Udaipur',
            ],
        ];
    }

    /**
     * Names we consider the same district even when a zone was typed with the
     * alternative spelling. The dropdown should not grow a duplicate when a
     * backfill run picks one spelling and a seed carries the other.
     *
     * @return array<string, array{state: string, canonical: string}>
     */
    public static function aliases(): array
    {
        return [
            'balasore' => ['state' => 'Odisha', 'canonical' => 'Baleswar'],
            'baleshwar' => ['state' => 'Odisha', 'canonical' => 'Baleswar'],
            'keonjhar' => ['state' => 'Odisha', 'canonical' => 'Kendujhar'],
            'sonepur' => ['state' => 'Odisha', 'canonical' => 'Subarnapur'],
            // Soro is a block inside Baleswar, not a district on its own.
            'soro' => ['state' => 'Odisha', 'canonical' => 'Baleswar'],
        ];
    }
}
