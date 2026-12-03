<?php

namespace Modules\Contract\App\Services;

use Illuminate\Support\Facades\DB;
use Morilog\Jalali\Jalalian;

class ContractNumberGenerator
{
    public function generate(string $type): string
    {
        if ($type === 'upstream') {
            return '';
        }

        return $this->suggestDownstream();
    }

    public function suggestDownstream(): string
    {
        $year = (string) Jalalian::now()->getYear();
        $prefix = $year . '/';
        $numbers = DB::table('contracts')->where('contract_number', 'like', $prefix . '%')->pluck('contract_number');
        $lastSequence = $numbers->map(fn ($number) => substr($number, strlen($prefix)))
            ->filter(fn ($sequence) => ctype_digit($sequence))->map(fn ($sequence) => (int) $sequence)->max() ?? 99;

        return $prefix . max(100, $lastSequence + 1);
    }

}
