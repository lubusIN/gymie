<?php

namespace App\Models;

use Database\Factories\PaymentMerchantConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Provider account used to collect gym-member payments.
 *
 * Credential columns contain references to secure configuration, never raw secrets.
 *
 * @property int $id
 * @property string $public_id
 * @property string $billing_context
 * @property string $provider
 * @property string $provider_account_id
 * @property string $mode
 * @property string $status
 * @property array<string, mixed>|null $capabilities
 * @property int $credentials_version
 * @property Carbon|null $last_validated_at
 * @property Carbon|null $disabled_at
 */
class PaymentMerchantConnection extends Model
{
    /** @use HasFactory<PaymentMerchantConnectionFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'public_id',
        'billing_context',
        'provider',
        'provider_account_id',
        'mode',
        'status',
        'capabilities',
        'credential_reference',
        'webhook_secret_reference',
        'credentials_version',
        'last_validated_at',
        'disabled_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'credential_reference',
        'webhook_secret_reference',
    ];

    /** @return HasMany<PaymentIntent, $this> */
    public function intents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<PaymentRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    /** @return HasMany<PaymentWebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(PaymentWebhookEvent::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'credentials_version' => 'integer',
            'last_validated_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $connection): void {
            $connection->public_id = $connection->public_id ?: (string) Str::uuid();
        });
    }
}
