<?php

namespace Modules\Party\App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Sanctum\HasApiTokens;
use Modules\Contract\App\Models\Contract;
use Modules\Auth\App\Models\User;

class Party extends Authenticatable
{
    use SoftDeletes, HasApiTokens;

    protected $fillable = [
        'name',
        'national_id',
        'registration_number',
        'economic_code',
        'type',
        'role',
        'address',
        'phone',
        'email',
        'website',
        'bank_name',
        'bank_account',
        'bank_account_holder',
        'iban',
        'user_id',
        'is_active',
        'otp_code',
        'otp_expires_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'otp_expires_at' => 'datetime',
    ];

    protected $hidden = ['otp_code'];

    public function isContractor(): bool { return in_array($this->role, ['contractor', 'both'], true); }
    public function canLogin(): bool { return $this->is_active && $this->isContractor() && filled($this->phone); }
    public function can($ability, $arguments = []): bool { return $ability === 'contracts.read' && $this->canLogin(); }
    public function getAccessibleContracts() { return Contract::query()->where('party_id', $this->id); }
    public function canAccessContract($contract): bool { return (int) $contract->party_id === (int) $this->id; }

    /**
     * رابطه با User (کاربر مرتبط - نماینده شرکت)
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * رابطه با Contract
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function contractorDocument(): HasOne
    {
        return $this->hasOne(ContractorDocument::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeContractors($query)
    {
        return $query->where('role', 'contractor');
    }

    public function scopeEmployers($query)
    {
        return $query->where('role', 'employer');
    }

    /**
     * Scope برای پیمانکاران بدون کاربر
     */
    public function scopeWithoutUser($query)
    {
        return $query->whereNull('user_id');
    }

    /**
     * Scope برای پیمانکاران با کاربر
     */
    public function scopeWithUser($query)
    {
        return $query->whereNotNull('user_id');
    }
}
