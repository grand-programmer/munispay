<?php

namespace App\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SimpleXMLElement;

final class MunisBilling
{
    public const XML_NAMESPACE = 'http://munis.ws.uz/';

    public const MAX_AMOUNT_MINOR = 99_999_999_999;

    private const MESSAGES = [
        0 => 'Успешно',
        1 => 'Номер заявки не найден',
        2 => 'В связи с истечением срока оплаты заявка не действительна',
        3 => 'Сумма по заявке полностью погашена',
        4 => 'Неверно указана сумма',
        5 => 'Сумма платежа превышает сумму оплаты по заявке',
        6 => 'Неверный код поставщика',
        7 => 'Неверный вид оплаты',
        9 => 'Не все реквизиты указаны',
        11 => 'Уже был такой платеж',
    ];

    public function getSubject(SimpleXMLElement $request): array
    {
        [$error, $number, $pinfl] = $this->identify($request);
        $application = $error === 0 ? $this->application($number, $pinfl) : null;
        [$code, $amount, $paid] = $error === 0 ? $this->paymentBalance($application) : [$error, 0, 0];

        if ($code !== 0) {
            return ['getSubjectResult' => [
                'confirm' => $this->confirm($code),
                'payee' => array_fill_keys(['branch', 'account', 'name', 'inn'], ''),
            ]];
        }

        $info = ['APP_NUM' => $application->appnum];
        if ($pinfl !== '') {
            $info['PINFL_INN'] = $pinfl;
        }
        $info += [
            'NAME' => mb_substr(trim($application->org_name), 0, 200),
            'DATE' => date('d.m.Y', strtotime(substr($application->created_at, 0, 10))),
            'AMOUNT' => $this->formatAmount($amount),
            'PAY_AMOUNT' => $this->formatAmount($paid),
            'SALDO' => $this->formatAmount($amount - $paid),
        ];

        $result = ['confirm' => $this->confirm(0), 'payee' => $this->payee()];
        foreach ($info as $element => $value) {
            $result['infoservice'][] = ['element' => $element, 'value' => $value];
        }

        return ['getSubjectResult' => $result];
    }

    public function receivePayment(SimpleXMLElement $request): array
    {
        if (! isset($request->payment)) {
            return $this->paymentResult(9);
        }

        $payment = $this->children($request->payment);
        [$error, $number, $pinfl] = $this->identify($payment);
        if ($error !== 0) {
            return $this->paymentResult($error);
        }

        $amount = $this->children($payment->amount);
        $currency = trim((string) $amount->currency);
        $minor = $this->amountMinor(trim((string) $amount->value));
        if ($minor === null || $currency !== config('munis.currency')) {
            return $this->paymentResult(4);
        }

        $system = $this->children($payment->sysinfo);
        $document = $this->children($payment->document);
        $details = [
            'bid' => trim((string) $system->bid),
            'tid' => trim((string) $system->tid),
            'sid' => trim((string) $system->sid),
            'document_number' => trim((string) $document->doc_n),
            'document_date' => trim((string) $document->doc_d),
        ];
        foreach ($details as $value) {
            if ($value === '' || mb_strlen($value) > 255) {
                return $this->paymentResult(9);
            }
        }
        if (trim((string) $payment->dsign) === '') {
            return $this->paymentResult(9);
        }

        $providedPayee = $this->children($payment->payee);
        $payee = $this->payee();
        foreach (['branch', 'account', 'inn'] as $field) {
            if (trim((string) $providedPayee->{$field}) !== $payee[$field]) {
                return $this->paymentResult(9);
            }
        }

        $transactionKey = hash('sha256', json_encode([$details['bid'], $details['tid']], JSON_THROW_ON_ERROR));
        $details += ['transaction_key' => $transactionKey, 'currency' => $currency, 'amount_minor' => $minor];

        try {
            return DB::transaction(function () use ($number, $pinfl, $details, $minor): array {
                $application = $this->application($number, $pinfl, lock: true);
                if ($application === null) {
                    return $this->paymentResult(1);
                }

                $previous = $this->duplicate($application->id, $details);
                if ($previous !== null) {
                    return $previous;
                }

                [$code, $amount, $paid] = $this->paymentBalance($application);
                if ($code !== 0) {
                    return $this->paymentResult($code);
                }
                if ($minor > $amount - $paid) {
                    return $this->paymentResult(5);
                }

                $createdAt = now();
                DB::table('munis_payments')->insert($details + [
                    'application_id' => $application->id,
                    'created_at' => $createdAt,
                ]);
                $id = DB::table('munis_payments')->where('transaction_key', $details['transaction_key'])->value('id');
                if ($id === null) {
                    throw new RuntimeException('Recorded Munis payment ID could not be retrieved.');
                }

                return $this->paymentResult(0, (string) $id);
            }, 5);
        } catch (UniqueConstraintViolationException $exception) {
            // Two applications can be locked independently while the bank transaction ID is shared.
            $application = $this->application($number, $pinfl);
            if ($application !== null && ($previous = $this->duplicate($application->id, $details)) !== null) {
                return $previous;
            }

            throw $exception;
        }
    }

    private function identify(SimpleXMLElement $request): array
    {
        if (! isset($request->settlement)) {
            return [9, '', ''];
        }

        $settlement = $this->children($request->settlement);
        $supplier = trim((string) $settlement->supplier);
        $code = trim((string) $settlement->code);
        if ($supplier === '' || $code === '') {
            return [9, '', ''];
        }
        if ($supplier !== '1212') {
            return [6, '', ''];
        }
        if ($code !== '01') {
            return [7, '', ''];
        }

        $fields = [];
        foreach ($request->subject ?? [] as $subject) {
            $subject = $this->children($subject);
            $key = (string) $subject->element;
            if (! in_array($key, ['APP_NUM', 'PINFL_INN'], true)) {
                continue;
            }
            if (array_key_exists($key, $fields)) {
                return [9, '', ''];
            }
            $fields[$key] = trim((string) $subject->value);
        }

        $number = $fields['APP_NUM'] ?? '';
        $pinfl = $fields['PINFL_INN'] ?? '';
        if ($number === '' || mb_strlen($number) > 10 || mb_strlen($pinfl) > 14) {
            return [9, '', ''];
        }

        return [0, $number, $pinfl];
    }

    private function children(SimpleXMLElement $element): SimpleXMLElement
    {
        return $element->children(self::XML_NAMESPACE);
    }

    private function application(string $number, string $pinfl, bool $lock = false): ?object
    {
        $query = StatPdfApplications::table('applications')
            ->where('appnum', $number)
            ->whereNull('deleted_at');
        if ($pinfl !== '') {
            $query->where(fn ($query) => $query->where('pin', $pinfl)->orWhere('tin', $pinfl));
        }
        if ($lock) {
            $query->lockForUpdate();
        }

        $query->select(['id', 'appnum', 'created_at', 'payment_id']);
        $db2 = DB::connection()->getDriverName() === 'db2';
        if ($db2) {
            // Preserve UTF-8 names across Windows ODBC character conversion.
            $query->selectRaw('HEX(CAST(ORG_NAME AS VARCHAR(1200) CCSID 1208)) AS ORG_NAME_HEX');
        } else {
            $query->addSelect('org_name');
        }
        $matches = $query->limit(2)->get();
        $application = $matches->count() === 1 ? $matches->first() : null;
        if ($application?->appnum !== $number) {
            return null;
        }
        if ($db2) {
            $application->org_name = $application->org_name_hex === null ? null : hex2bin($application->org_name_hex);
        }

        return $application;
    }

    private function paymentBalance(?object $application): array
    {
        if ($application === null) {
            return [1, 0, 0];
        }
        if (trim((string) $application->payment_id) !== '') {
            return [3, 0, 0];
        }

        $prices = StatPdfApplications::table('application_price')
            ->where('application_id', $application->id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['tariff_id', 'price'])
            ->unique('tariff_id');
        $amount = 0;
        foreach ($prices as $price) {
            $minor = $this->decimalToMinor(trim((string) $price->price));
            if ($minor === null || ($amount += $minor) > self::MAX_AMOUNT_MINOR) {
                return [4, 0, 0];
            }
        }

        $paid = (int) DB::table('munis_payments')->where('application_id', $application->id)->sum('amount_minor');
        if ($amount > 0 && $paid >= $amount) {
            return [3, $amount, $paid];
        }

        $payable = StatPdfApplications::table('application_status')
            ->where('application_id', $application->id)
            ->where('status_id', 4)
            ->whereNull('deleted_at')
            ->first(['id']);
        if ($payable === null) {
            return [1, 0, 0];
        }
        if (trim((string) $application->org_name) === '' || $application->created_at === null) {
            return [9, 0, 0];
        }

        return [$amount > 0 ? 0 : 4, $amount, $paid];
    }

    private function amountMinor(string $value): ?int
    {
        $minor = match (config('munis.amount_unit')) {
            'minor' => preg_match('/^[0-9]{1,11}$/D', $value) ? (int) $value : 0,
            'major' => $this->decimalToMinor($value),
            default => throw new RuntimeException('MUNIS_AMOUNT_UNIT must be minor or major.'),
        };

        return $minor > 0 && $minor <= self::MAX_AMOUNT_MINOR ? $minor : null;
    }

    private function decimalToMinor(string $value): ?int
    {
        if (! preg_match('/^([0-9]{1,9})(?:[.,]([0-9]{1,2}))?$/D', $value, $matches)) {
            return null;
        }

        return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function formatAmount(int $minor): string
    {
        $whole = preg_replace('/\B(?=(?:\d{3})+(?!\d))/', ' ', (string) intdiv($minor, 100));

        return $whole.','.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function payee(): array
    {
        $payee = config('munis.payee');
        foreach ($payee as $value) {
            if (trim($value) === '') {
                throw new RuntimeException('Munis payee configuration is incomplete.');
            }
        }

        return $payee;
    }

    private function duplicate(string $applicationId, array $details): ?array
    {
        $previous = DB::table('munis_payments')->where('transaction_key', $details['transaction_key'])->first();
        if ($previous === null) {
            return null;
        }

        $samePayment = trim($previous->application_id) === trim($applicationId);
        foreach ($details as $field => $value) {
            $samePayment = $samePayment && (string) $previous->{$field} === (string) $value;
        }

        return $this->paymentResult(11, $samePayment ? (string) $previous->id : '');
    }

    private function confirm(int $code): array
    {
        return ['code' => (string) $code, 'message' => self::MESSAGES[$code]];
    }

    private function paymentResult(int $code, string $id = ''): array
    {
        return ['affirm' => ['confirm' => $this->confirm($code), 'statement' => ['id' => $id]]];
    }
}
