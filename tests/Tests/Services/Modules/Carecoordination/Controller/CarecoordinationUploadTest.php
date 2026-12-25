<?php

/**
 * The C-CDA upload tells the page when a file could not be stored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\CarecoordinationController;
use Carecoordination\Model\CarecoordinationTable;
use Document;
use Documents\Controller\DocumentsController;
use Documents\Model\DocumentsTable;
use Laminas\Stdlib\Parameters;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CarecoordinationUploadTest extends TestCase
{
    /** An older CCD, which the upload stores and lists without staging it. */
    private const C32 = '<ClinicalDocument xmlns="urn:hl7-org:v3"><templateId root="2.16.840.1.113883.3.88.11.32.1"/></ClinicalDocument>';
    private const SESSION_VALUES = ['authUser' => 'admin', 'authUserID' => 1, 'authProvider' => 'Default'];

    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (self::SESSION_VALUES as $key => $value) {
            if ($session->has($key)) {
                $this->savedSession[$key] = $session->get($key);
            }
            $session->set($key, $value);
        }
    }

    protected function tearDown(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (array_keys(self::SESSION_VALUES) as $key) {
            $session->remove($key);
        }
        foreach ($this->savedSession as $key => $value) {
            $session->set($key, $value);
        }
    }

    #[Test]
    public function acceptsAStoredFile(): void
    {
        self::assertSame(['status' => 200, 'stored' => 1], $this->upload());
    }

    #[Test]
    public function reportsAFileThatIsNotXml(): void
    {
        self::assertSame(['status' => 500, 'stored' => 0], $this->upload('text/plain'));
    }

    #[Test]
    public function reportsAFileThatCannotBeStored(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $saved = $globals->get('oer_config');
        self::assertIsArray($saved);
        // Nothing can be created below a path that is not a directory. PHP also warns about that.
        $globals->set('oer_config', array_replace_recursive($saved, ['documents' => ['repository' => '/dev/null/']]));
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $result = $this->upload();
        } finally {
            restore_error_handler();
            $globals->set('oer_config', $saved);
        }

        self::assertSame(['status' => 500, 'stored' => 0], $result);
    }

    #[Test]
    public function acceptsAFileThatWentToRemoteStorage(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $had = $globals->has('documentStoredRemotely');
        $saved = $globals->get('documentStoredRemotely');
        $globals->set('documentStoredRemotely', 'remote-id');
        try {
            $result = $this->upload();
        } finally {
            $globals->set('documentStoredRemotely', $saved);
            if (!$had) {
                $globals->remove('documentStoredRemotely');
                unset($GLOBALS['documentStoredRemotely']);
            }
        }

        self::assertSame(['status' => 200, 'stored' => 0], $result);
    }

    /**
     * Uploads one file to the import page, then removes what it stored.
     *
     * @return array{status: int, stored: int} the response's HTTP status, and how many documents were stored
     */
    private function upload(string $type = 'text/xml'): array
    {
        $filesystem = new Filesystem();
        $file = $filesystem->tempnam(sys_get_temp_dir(), 'ccda');
        $filesystem->dumpFile($file, self::C32);
        $savedFiles = $_FILES;
        $_FILES = ['file' => ['name' => basename($file) . '.xml', 'type' => $type, 'tmp_name' => $file, 'size' => strlen(self::C32), 'error' => 0]];
        $documentsController = new DocumentsController(new DocumentsTable());
        $controller = new CarecoordinationController(new CarecoordinationTable(), $documentsController);
        $controller->getRequest()->setMethod('POST');
        $controller->getRequest()->setPost(new Parameters([
            'upload' => '1',
            'patient_id' => '00',
            'document_category' => QueryUtils::fetchSingleValue("SELECT id FROM categories WHERE name = 'CCDA'", 'id'),
        ]));
        try {
            $controller->uploadAction();
        } finally {
            $_FILES = $savedFiles;
            $filesystem->remove($file);
            $ids = $documentsController->getUploadedDocumentIds();
            foreach ($ids as $id) {
                $filesystem->remove(substr((new Document($id))->get_url() ?? '', strlen('file://')));
                QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$id]);
                QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$id]);
            }
        }
        return ['status' => $controller->getResponse()->getStatusCode(), 'stored' => count($ids)];
    }
}
