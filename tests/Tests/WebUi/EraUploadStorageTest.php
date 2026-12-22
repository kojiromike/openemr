<?php

/**
 * An ERA upload reaches documents/era and EDI History only when ZIP extraction and parsing succeed.
 *
 * Setup is HTTP-only: admin signs in and posts the file to interface/billing/sl_eob_search.php, the
 * same way the ERA upload form does. The test inspects the files the page writes and cleans them up.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class EraUploadStorageTest extends TestCase
{
    private const ERA_PAGE = '/interface/billing/sl_eob_search.php';
    private const ERA_NAME = '20260101_42_60054';

    private static string $documentsDir = '';
    private static bool $createdHistoryDir = false;

    private string $baseUrl = '';
    private ?Client $http = null;
    private string $token = '';

    public static function setUpBeforeClass(): void
    {
        self::$documentsDir = dirname(__DIR__, 3) . '/sites/default/documents';
        $historyDir = self::$documentsDir . '/edi/history/f835';
        if (!is_dir($historyDir)) {
            mkdir($historyDir, 0755, true);
            self::$createdHistoryDir = true;
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::removeUploadedFiles();
        if (self::$createdHistoryDir) {
            $historyDir = self::$documentsDir . '/edi/history/f835';
            if (is_dir($historyDir) && scandir($historyDir) === ['.', '..']) {
                rmdir($historyDir);
            }
            self::$createdHistoryDir = false;
        }
    }

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            // @codeCoverageIgnoreStart
            // Defensive — no webui job sets this variable.
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
            // @codeCoverageIgnoreEnd
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        $this->http = $http;
        if ($http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            // @codeCoverageIgnoreStart
            // Defensive — the webui jobs that run this test sit behind Apache or nginx, which
            // always send a Server header.
            $message = 'The ERA upload test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }
        $this->signIn();
        self::removeUploadedFiles();
    }

    protected function tearDown(): void
    {
        self::removeUploadedFiles();
    }

    #[Test]
    public function parseErrorDoesNotStoreTheUploadedEra(): void
    {
        $content = str_replace('IEA*1*000000042~', 'IEA*1*999999999~', self::validEra());
        $response = $this->upload($content, 'partial.edi');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Ending interchange control number mismatch', (string) $response->getBody());
        $this->assertFileDoesNotExist($this->eraPath());
        $this->assertFileDoesNotExist($this->historyPath());
    }

    #[Test]
    public function corruptZipDoesNotStoreAnything(): void
    {
        $response = $this->upload('not a zip file', 'corrupt.zip');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Unable to open ZIP archive', (string) $response->getBody());
        $this->assertFileDoesNotExist($this->eraPath());
        $this->assertFileDoesNotExist($this->historyPath());
    }

    #[Test]
    public function validEraIsStoredWithItsEdiHistoryCopy(): void
    {
        $response = $this->upload(self::validEra(), 'valid.edi');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('Unable to save the ERA file', (string) $response->getBody());
        $this->assertSame(self::validEra(), file_get_contents($this->eraPath()));
        $this->assertSame(self::validEra(), file_get_contents($this->historyPath()));
    }

    #[Test]
    public function validZipIsExtractedAndStored(): void
    {
        $response = $this->upload(self::zipContaining(self::validEra()), 'valid.zip');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::validEra(), file_get_contents($this->eraPath()));
        $this->assertSame(self::validEra(), file_get_contents($this->historyPath()));
    }

    private function signIn(): void
    {
        $http = $this->http;
        $this->assertInstanceOf(Client::class, $http);
        $http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $matched = Preg::match('/var csrf_token_js = "([0-9a-f]+)"/', (string) $main->getBody(), $match);
        $this->assertSame(1, $matched, 'admin signed in');
        $this->token = $match[1];
    }

    private function upload(string $contents, string $filename): ResponseInterface
    {
        $http = $this->http;
        $this->assertInstanceOf(Client::class, $http);
        return $http->post($this->baseUrl . self::ERA_PAGE, [
            'multipart' => [
                ['name' => 'form_search', 'contents' => 'Upload'],
                ['name' => 'csrf_token_form', 'contents' => $this->token],
                [
                    'name' => 'form_erafile',
                    'contents' => $contents,
                    'filename' => $filename,
                ],
            ],
        ]);
    }

    private function eraPath(): string
    {
        return self::$documentsDir . '/era/' . self::ERA_NAME . '.edi';
    }

    private function historyPath(): string
    {
        return self::$documentsDir . '/edi/history/f835/' . self::ERA_NAME . '.835';
    }

    private static function removeUploadedFiles(): void
    {
        $eraPath = self::$documentsDir . '/era/' . self::ERA_NAME . '.edi';
        if (is_file($eraPath)) {
            unlink($eraPath);
        }
        $historyPath = self::$documentsDir . '/edi/history/f835/' . self::ERA_NAME . '.835';
        if (is_file($historyPath)) {
            unlink($historyPath);
        }
    }

    private static function zipContaining(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'era_zip_');
        if (!is_string($path)) {
            throw new \RuntimeException('Could not create a temporary file');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
            unlink($path);
            throw new \RuntimeException('Could not create a test ZIP archive');
        }
        $zip->addFromString('remit.edi', $contents);
        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);
        if (!is_string($contents)) {
            throw new \RuntimeException('Could not read the test ZIP archive');
        }
        return $contents;
    }

    private static function validEra(): string
    {
        return implode("\n", [
            'ISA*00*          *00*          *ZZ*PAYER          *ZZ*RECEIVER       *260101*1200*^*00501*000000042*0*P*:~',
            'GS*HP*PAYER*RECEIVER*20260101*1200*1*X*005010X221A1~',
            'ST*835*0001~',
            'BPR*I*0*C*NON************20260101~',
            'TRN*1*12345*1234567890~',
            'DTM*405*20260101~',
            'N1*PR*TEST PAYER~',
            'REF*2U*60054~',
            'N1*PE*TEST PROVIDER*XX*1234567890~',
            'LX*1~',
            'CLP*CLAIM001*1*100.00*0*0*MC*12345~',
            'NM1*QC*1*DOE*JOHN****MI*123456789~',
            'SVC*HC:99213*100.00*0~',
            'DTM*472*20260101~',
            'CAS*OA*96*100.00~',
            'SE*14*0001~',
            'GE*1*1~',
            'IEA*1*000000042~',
        ]);
    }
}
