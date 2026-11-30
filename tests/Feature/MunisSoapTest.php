<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use SimpleXMLElement;
use Tests\TestCase;

class MunisSoapTest extends TestCase
{
    use RefreshDatabase;

    private const SETTLEMENT = '<settlement><supplier>1212</supplier><code>01</code></settlement>';

    private const SUBJECT = '<subject><element>APP_NUM</element><value>0000000001</value></subject>';

    private const APPLICATION_ID = '13d10733-cc6b-473e-baa0-26426e269c53';

    private const PAYEE = '<payee><branch>00001</branch><account>01234567890123456789</account><name>Test</name><inn>123456789</inn></payee>';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'munis.endpoint' => 'https://billing.example.test/munis',
            'munis.amount_unit' => 'minor',
            'munis.payee' => ['branch' => '00001', 'account' => '01234567890123456789', 'name' => 'Test', 'inn' => '123456789'],
        ]);

        Schema::create('applications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('appnum');
            $table->string('org_name');
            $table->string('pin')->nullable();
            $table->string('tin')->nullable();
            $table->string('payment_id')->nullable();
            $table->timestamp('created_at');
            $table->softDeletes();
        });
        Schema::create('application_price', function (Blueprint $table): void {
            $table->id();
            $table->uuid('application_id');
            $table->unsignedBigInteger('tariff_id');
            $table->decimal('price', 16, 2);
            $table->softDeletes();
        });
        Schema::create('application_status', function (Blueprint $table): void {
            $table->id();
            $table->uuid('application_id');
            $table->unsignedBigInteger('status_id');
            $table->softDeletes();
        });

        DB::table('applications')->insert([
            'id' => self::APPLICATION_ID,
            'appnum' => '0000000001',
            'org_name' => 'Applicant & Co',
            'created_at' => '2026-11-27 12:00:00',
            'pin' => '12345678901234',
        ]);
        DB::table('application_price')->insert([
            ['application_id' => self::APPLICATION_ID, 'tariff_id' => 1, 'price' => '1000.10'],
            ['application_id' => self::APPLICATION_ID, 'tariff_id' => 2, 'price' => '234.46'],
            ['application_id' => self::APPLICATION_ID, 'tariff_id' => 2, 'price' => '234.46'],
        ]);
        DB::table('application_status')->insert(['application_id' => self::APPLICATION_ID, 'status_id' => 4]);
    }

    public function test_wsdl_exposes_configured_address_and_sample_operations(): void
    {
        $this->get('/munis?wsdl')->assertNotFound();
        $this->get('/')->assertRedirect('/munis/munis?wsdl');
        $response = $this->get('/munis/munis?wsdl')->assertOk();
        $this->assertStringContainsString('location="https://billing.example.test/munis"', $response->getContent());
        $this->assertStringContainsString('name="getSubject"', $response->getContent());
        $this->assertStringContainsString('name="receivePayment"', $response->getContent());
    }

    public function test_subject_lookup_returns_the_1212_dictionary_and_checks_optional_identifier(): void
    {
        $payload = self::SETTLEMENT.self::SUBJECT;
        $result = $this->soapResult($this->soap('getSubject', $payload));
        $this->assertSame('0', (string) $result->confirm->code);
        $this->assertSame('01234567890123456789', (string) $result->payee->account);
        $this->assertSame([
            'APP_NUM' => '0000000001',
            'NAME' => 'Applicant & Co',
            'DATE' => '27.11.2026',
            'AMOUNT' => '1 234,56',
            'PAY_AMOUNT' => '0,00',
            'SALDO' => '1 234,56',
        ], $this->info($result));

        $result = $this->soapResult($this->soap('getSubject', $payload.'<subject><element>PINFL_INN</element><value>12345678901234</value></subject>'));
        $this->assertSame('12345678901234', $this->info($result)['PINFL_INN']);
        $result = $this->soapResult($this->soap('getSubject', $payload.'<subject><element>PINFL_INN</element><value>999999999</value></subject>'));
        $this->assertSame('1', (string) $result->confirm->code);
        $this->assertSame('9', (string) $this->soapResult($this->soap('getSubject', ''))->confirm->code);
        $this->assertSame('9', (string) $this->soapResult($this->soap('getSubject', self::SETTLEMENT))->confirm->code);
        $this->assertSame('9', (string) $this->soapResult($this->soap('receivePayment', ''))->confirm->code);
    }

    public function test_partial_payment_retries_and_overpayment_do_not_change_balance_twice(): void
    {
        $payment = $this->payment('00001', '50000');
        $result = $this->soapResult($this->soap('receivePayment', $payment));
        $id = (string) $result->statement->id;
        $this->assertSame('0', (string) $result->confirm->code);
        $this->assertNotSame('', $id);

        $duplicate = $this->soapResult($this->soap('receivePayment', $payment));
        $this->assertSame('11', (string) $duplicate->confirm->code);
        $this->assertSame($id, (string) $duplicate->statement->id);

        $result = $this->soapResult($this->soap('getSubject', self::SETTLEMENT.self::SUBJECT));
        $this->assertSame('500,00', $this->info($result)['PAY_AMOUNT']);
        $this->assertSame('734,56', $this->info($result)['SALDO']);
        $result = $this->soapResult($this->soap('receivePayment', $this->payment('00002', '73457')));
        $this->assertSame('5', (string) $result->confirm->code);
        $this->assertDatabaseCount('munis_payments', 1);
        $this->assertDatabaseHas('munis_payments', ['application_id' => self::APPLICATION_ID, 'amount_minor' => 50000]);

        config(['munis.amount_unit' => 'major']);
        $result = $this->soapResult($this->soap('receivePayment', $this->payment('00002', '734,56')));
        $this->assertSame('0', (string) $result->confirm->code);
        $result = $this->soapResult($this->soap('getSubject', self::SETTLEMENT.self::SUBJECT));
        $this->assertSame('3', (string) $result->confirm->code);
    }

    public function test_conflicting_retry_and_application_without_payment_status_are_rejected(): void
    {
        $this->soap('receivePayment', $this->payment('00001', '50000'))->assertOk();
        $result = $this->soapResult($this->soap('receivePayment', $this->payment('00001', '49999')));
        $this->assertSame('11', (string) $result->confirm->code);
        $this->assertSame('', (string) $result->statement->id);

        DB::table('application_status')->update(['deleted_at' => now()]);
        $result = $this->soapResult($this->soap('receivePayment', $this->payment('00002', '1')));
        $this->assertSame('1', (string) $result->confirm->code);
        $this->assertDatabaseCount('munis_payments', 1);
    }

    public function test_application_number_must_resolve_to_one_unpaid_statpdf_application(): void
    {
        $duplicate = (array) DB::table('applications')->first();
        $duplicate['id'] = 'ff3f2734-9936-4959-88ee-548d546961de';
        $duplicate['pin'] = null;
        DB::table('applications')->insert($duplicate);

        $payload = self::SETTLEMENT.self::SUBJECT;
        $this->assertSame('1', (string) $this->soapResult($this->soap('getSubject', $payload))->confirm->code);
        $payload .= '<subject><element>PINFL_INN</element><value>12345678901234</value></subject>';
        $this->assertSame('0', (string) $this->soapResult($this->soap('getSubject', $payload))->confirm->code);

        DB::table('applications')->where('id', self::APPLICATION_ID)->update(['payment_id' => 'existing-payment']);
        $this->assertSame('3', (string) $this->soapResult($this->soap('getSubject', $payload))->confirm->code);
    }

    public function test_untrusted_requests_cannot_read_an_application_or_record_a_payment(): void
    {
        $this->soap('getSubject', self::SETTLEMENT.self::SUBJECT, clientVerified: false)->assertForbidden();
        $this->soap('receivePayment', $this->payment('00001', '100'), signatureVerified: false)->assertForbidden();
        $this->assertDatabaseCount('munis_payments', 0);
    }

    public function test_soap_rejects_an_invalid_contract_payload(): void
    {
        $this->soap('getSubject', '<extra/>')->assertStatus(500)->assertSee('soap:Client');
        $this->assertDatabaseCount('munis_payments', 0);
    }

    private function soap(string $operation, string $payload, bool $clientVerified = true, bool $signatureVerified = true): TestResponse
    {
        $xml = <<<XML
            <soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
              <soap:Body><$operation xmlns="http://munis.ws.uz/">$payload</$operation></soap:Body>
            </soap:Envelope>
            XML;

        return $this->call('POST', '/munis/munis', [], [], [], [
            'CONTENT_TYPE' => 'text/xml',
            'HTTP_SOAPACTION' => '""',
            'HTTP_MUNIS_CLIENT_VERIFIED' => '1',
            'HTTP_MUNIS_SIGNATURE_VERIFIED' => '1',
            'MUNIS_CLIENT_VERIFIED' => $clientVerified ? '1' : '0',
            'MUNIS_SIGNATURE_VERIFIED' => $signatureVerified ? '1' : '0',
        ], $xml);
    }

    private function soapResult(TestResponse $response): SimpleXMLElement
    {
        $xml = simplexml_load_string($response->assertOk()->getContent());
        $xml->registerXPathNamespace('m', 'http://munis.ws.uz/');

        return $xml->xpath('//m:getSubjectResult | //m:affirm')[0]->children('http://munis.ws.uz/');
    }

    private function info(SimpleXMLElement $result): array
    {
        $info = [];
        foreach ($result->infoservice as $item) {
            $item = $item->children('http://munis.ws.uz/');
            $info[(string) $item->element] = (string) $item->value;
        }

        return $info;
    }

    private function payment(string $tid, string $amount): string
    {
        $payee = self::PAYEE;
        $settlement = self::SETTLEMENT;
        $subject = self::SUBJECT;

        return <<<XML
            <payment>
              <confirm><code>0</code><message/></confirm>
              <sysinfo><data>2026-11-27</data><time>12:00:00</time><bid>001</bid><tid>$tid</tid><sid>123</sid><hash>fixture</hash></sysinfo>
              <payer><branch>00002</branch><account>00000000000000000001</account><name>Payer</name><inn>111111111</inn></payer>
              $payee
              <purpose><code>01</code><text>Test</text></purpose>
              <amount><currency>860</currency><value>$amount</value></amount>
              <document><doc_n>$tid</doc_n><doc_d>27.11.2026</doc_d></document>
              $settlement
              $subject
              <dsign>verified-by-test-gateway</dsign>
            </payment>
            XML;
    }
}
