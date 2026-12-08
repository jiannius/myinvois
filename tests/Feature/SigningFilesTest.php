<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Jiannius\Myinvois\Helpers\Signature;
use Jiannius\Myinvois\Myinvois;
use Jiannius\Myinvois\Tests\Fixtures\CertFixture;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * services.myinvois.private_key_path / certificate_path. All keys are throwaway ones
 * generated here. Assertions on PEM content use assertTrue / assertFalse on purpose:
 * a failing string assertion would print the content.
 */
class SigningFilesTest extends TestCase
{
    protected string $dir;

    protected function setUp() : void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/myinvois-signing-'.bin2hex(random_bytes(8));

        mkdir($this->dir, 0700);

        Http::preventStrayRequests();
        Http::fake([
            '*/connect/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*documentsubmissions*' => Http::response(['submissionUid' => 'SUB1', 'acceptedDocuments' => []]),
        ]);
    }

    protected function tearDown() : void
    {
        foreach (glob($this->dir.'/*') as $file) unlink($file);

        rmdir($this->dir);

        parent::tearDown();
    }

    protected function file(string $name, string $content) : string
    {
        $path = $this->dir.'/'.$name;

        file_put_contents($path, $content);
        chmod($path, 0600);

        return $path;
    }

    protected function configure(array $settings) : void
    {
        foreach ($settings as $key => $value) config()->set('services.myinvois.'.$key, $value);
    }

    protected function configurePaths(array $pair) : void
    {
        $this->configure([
            'private_key_path' => $this->file('private.key', $pair['private_key']),
            'certificate_path' => $this->file('certificate.pem', $pair['certificate']),
        ]);
    }

    protected function myinvois() : Myinvois
    {
        return (new Myinvois)->setClientId('id')->setClientSecret('secret');
    }

    /** Submit, then check the posted document carries $pair's certificate and signature. */
    protected function assertSignedWith(array $pair, ?Myinvois $myinvois = null) : void
    {
        ($myinvois ?? $this->myinvois())->submitDocuments([DocumentFixture::invoice()]);

        $posted = Http::recorded(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), 'documentsubmissions'))->values();

        $this->assertCount(1, $posted);

        $document = json_decode(base64_decode($posted[0][0]['documents'][0]['document']), true);
        $signature = 'Invoice.0.UBLExtensions.0.UBLExtension.0.ExtensionContent.0.UBLDocumentSignatures.0.SignatureInformation.0.Signature.0.';

        $this->assertTrue(
            data_get($document, $signature.'KeyInfo.0.X509Data.0.X509Certificate.0._') === Signature::getCertificateRawContent($pair['certificate']),
            'The document does not carry the expected certificate',
        );

        $value = base64_decode(data_get($document, $signature.'SignatureValue.0._'));

        unset($document['Invoice'][0]['UBLExtensions'], $document['Invoice'][0]['Signature']);

        $this->assertSame(1, openssl_verify(Signature::toJson($document), $value, openssl_pkey_get_public($pair['certificate']), OPENSSL_ALGO_SHA256));
    }

    /** The message of the refusal; nothing may have been sent. */
    protected function refusal() : string
    {
        try {
            $this->myinvois()->submitDocuments([DocumentFixture::invoice()]);
        }
        catch (\Exception $e) {
            Http::assertNothingSent();
            $this->assertSame(\Exception::class, $e::class);
            $this->assertNull($e->getPrevious());

            return $e->getMessage();
        }

        $this->fail('Expected the submission to be refused');
    }

    protected function assertNoPemContent(string $message, array $pair) : void
    {
        foreach ($pair as $pem) {
            foreach (array_filter(explode("\n", $pem)) as $line) {
                $this->assertFalse(str_contains($message, $line), 'The message contains PEM content');
            }
        }
    }

    #[Test]
    public function it_signs_with_the_key_and_certificate_read_from_files() : void
    {
        $pair = CertFixture::make();

        $this->configurePaths($pair);

        $this->assertSignedWith($pair);
    }

    #[Test]
    public function it_still_signs_with_the_config_values() : void
    {
        $pair = CertFixture::make();

        $this->configure($pair);

        $this->assertSignedWith($pair);
    }

    #[Test]
    public function a_blank_path_falls_back_to_the_value() : void
    {
        $pair = CertFixture::make();

        $this->configure([...$pair, 'private_key_path' => '', 'certificate_path' => '  ']);

        $this->assertSignedWith($pair);
    }

    #[Test]
    public function the_path_wins_over_the_config_value() : void
    {
        $pair = CertFixture::generate();

        $this->configure(CertFixture::make());
        $this->configurePaths($pair);

        $this->assertSignedWith($pair);
    }

    #[Test]
    public function a_value_set_on_the_client_wins_over_the_configured_path() : void
    {
        $pair = CertFixture::generate();

        $this->configurePaths(CertFixture::make());

        $this->assertSignedWith($pair, $this->myinvois()
            ->setPrivateKey($pair['private_key'])
            ->setCertificate($pair['certificate']));
    }

    #[Test]
    public function the_files_are_not_read_until_signing() : void
    {
        $this->configure([
            'private_key_path' => $this->dir.'/not-there.key',
            'certificate_path' => $this->dir.'/not-there.pem',
        ]);

        $settings = $this->myinvois()->getSettings();

        $this->assertNull($settings['private_key']);
        $this->assertSame($this->dir.'/not-there.key', $settings['private_key_path']);
    }

    public static function settings() : array
    {
        return [
            'private key' => ['private_key', 'services.myinvois.private_key_path (MYINVOIS_PRIVATE_KEY_PATH)'],
            'certificate' => ['certificate', 'services.myinvois.certificate_path (MYINVOIS_CERTIFICATE_PATH)'],
        ];
    }

    #[Test]
    #[DataProvider('settings')]
    public function a_missing_file_is_refused_by_setting_name_and_never_falls_back(string $key, string $setting) : void
    {
        $pair = CertFixture::make();

        $this->configure($pair);
        $this->configurePaths($pair);
        $this->configure([$key.'_path' => $this->dir.'/not-there']);

        $this->assertSame("The file set in $setting is missing or not readable", $this->refusal());
    }

    #[Test]
    #[DataProvider('settings')]
    public function an_unreadable_file_is_refused_by_setting_name(string $key, string $setting) : void
    {
        $this->configurePaths(CertFixture::make());

        $path = config('services.myinvois.'.$key.'_path');

        chmod($path, 0000);

        if (is_readable($path)) $this->markTestSkipped('This user can read a mode 000 file');

        $this->assertSame("The file set in $setting is missing or not readable", $this->refusal());
    }

    #[Test]
    #[DataProvider('settings')]
    public function a_directory_or_an_empty_file_is_refused(string $key, string $setting) : void
    {
        $this->configurePaths(CertFixture::make());
        $this->configure([$key.'_path' => $this->dir]);

        $this->assertSame("The file set in $setting is missing or not readable", $this->refusal());

        $this->configure([$key.'_path' => $this->file('empty', "\n")]);

        $this->assertSame("The file set in $setting is empty", $this->refusal());
    }

    #[Test]
    #[DataProvider('settings')]
    public function content_pasted_into_a_path_setting_is_not_repeated_in_the_error(string $key, string $setting) : void
    {
        $pair = CertFixture::make();

        $this->configurePaths($pair);
        $this->configure([$key.'_path' => $pair[$key]]);

        $message = $this->refusal();

        $this->assertNoPemContent($message, $pair);
        $this->assertSame("$setting must be the path of a file, not its content", $message);

        // flattened to one line with the markers stripped, it just looks like a bad path
        $this->configure([$key.'_path' => implode('', array_slice(array_filter(explode("\n", $pair[$key])), 1, -1))]);

        $message = $this->refusal();

        $this->assertNoPemContent($message, $pair);
        $this->assertSame("The file set in $setting is missing or not readable", $message);
    }

    #[Test]
    public function a_certificate_file_that_also_holds_the_key_is_refused() : void
    {
        $pair = CertFixture::make();

        $this->configurePaths($pair);
        $this->configure(['certificate_path' => $this->file('bundle.pem', $pair['certificate'].$pair['private_key'])]);

        $message = $this->refusal();

        $this->assertNoPemContent($message, $pair);
        $this->assertSame('The file set in services.myinvois.certificate_path (MYINVOIS_CERTIFICATE_PATH) holds a private key; it must hold the certificate only', $message);
    }

    #[Test]
    public function files_with_windows_line_endings_and_surrounding_blank_lines_sign_the_same() : void
    {
        $pair = CertFixture::make();

        $this->configurePaths(array_map(fn ($pem) => "\r\n".str_replace("\n", "\r\n", $pem)."\r\n", $pair));

        $this->assertSignedWith($pair);
    }
}
