<?php
namespace App\Services;
use App\Models\AppSetting;
class PublicPaymentSettings
{
    public function values(): array
    {
        return [
            'waive_fees' => AppSetting::valueFor('public_payment_waive_fees', '0') === '1',
            'enabled' => AppSetting::valueFor('public_payments_enabled', '0') === '1',
            'methods' => array_filter(explode(',', AppSetting::valueFor('public_payment_methods', ''))),
            'admin_email' => AppSetting::valueFor('public_payment_admin_email', '1') === '1',
            'minimum' => AppSetting::valueFor('public_payment_minimum', ''),
            'maximum' => AppSetting::valueFor('public_payment_maximum', ''),
            'confirmation' => AppSetting::valueFor('public_payment_confirmation', "Thank you! Your payment has been received. We'll email your confirmation shortly."),
        ];
    }
    public function squareConfiguration(): array
    {
        $config = app(SquareProcessingFee::class)->clientConfiguration();
        $config['public_fee_waived'] = $this->values()['waive_fees'];
        if ($config['public_fee_waived']) $config['enabled'] = false;
        return $config;
    }
    public function adminEmail(): string
    {
        return (string) (AppSetting::valueFor('admin_notice_email_address') ?: AppSetting::valueFor('reply_to_email') ?: AppSetting::valueFor('company_email', ''));
    }
    public function methods(): array
    {
        $selected = $this->values()['methods'];
        return array_values(array_filter(app(PaymentMethodConfigurationService::class)->enabled(), fn ($method) =>
            in_array($method['key'], $selected, true) && ($method['key'] !== 'card' || $this->cardReady())));
    }
    public function cardReady(): bool
    {
        $square = app(SquareProcessingFee::class)->clientConfiguration();
        return AppSetting::valueFor('card_provider') === 'square' && $square['experience'] === 'landpay'
            && filled($square['application_id']) && filled($square['location_id'])
            && filled(AppSetting::encryptedValueFor('square_api_secret'))
            && filled(AppSetting::encryptedValueFor('square_webhook_secret'));
    }
}
