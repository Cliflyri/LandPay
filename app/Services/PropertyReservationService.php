<?php
namespace App\Services;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class PropertyReservationService
{
    public function details(int $id, string $option): array
    {
        try {
            $response = Http::acceptJson()->timeout(8)->withoutRedirecting()->get(
                config('public_payments.reservation_details_url'),
                ['property_id'=>$id, 'purchase_option'=>$option]
            );
            $data = $response->successful() ? $response->json() : null;
            if (!is_array($data) || ($data['property_id'] ?? null) !== $id
                || ($data['purchase_option'] ?? null) !== $option
                || !in_array($option, ['cash','payments'], true)
                || !is_string($data['parcel'] ?? null) || !is_string($data['description'] ?? null)
                || !is_int($data['down_payment'] ?? null) || !is_int($data['document_fee'] ?? null)
                || !is_int($data['price'] ?? null) || $data['price'] <= 0
                || $data['down_payment'] <= 0 || $data['document_fee'] < 0
                || ($data['amount'] ?? null) !== $data['down_payment'] + $data['document_fee']) {
                throw new \RuntimeException;
            }
            return array_intersect_key($data, array_flip(['property_id','parcel','description','purchase_option','price','down_payment','document_fee','amount']));
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['reservation'=>'This property cannot be reserved online right now. Please return to the property page or contact MohaveDeals.']);
        }
    }
    public function verify(array $saved): array
    {
        $current = $this->details($saved['property_id'], $saved['purchase_option']);
        if ($current != $saved) {
            throw ValidationException::withMessages(['reservation'=>'The property details have changed. Please reopen Reserve Now from the property page and review the updated details.']);
        }
        return $current;
    }
    public function purpose(array $details): string
    {
        return 'Property reservation: listing #'.$details['property_id'].'; parcel '.$details['parcel'].'; '
            .($details['purchase_option'] === 'cash' ? 'Cash purchase' : 'Payment plan').'.';
    }
}
