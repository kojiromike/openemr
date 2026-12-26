<?php

/**
 * The staff list a portal patient may write to, against the real users table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Portal;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\PortalMessagingRecipients;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PortalMessagingRecipientsTest extends TestCase
{
    private PortalMessagingRecipients $recipients;

    protected function setUp(): void
    {
        $this->recipients = new PortalMessagingRecipients();
    }

    #[Test]
    public function onlyActivePortalUsersWithALoginAreOffered(): void
    {
        $this->withoutTheSitesPortalUsers(function (): void {
            $this->installUser('phpunit-offered', 1, 1);
            $this->installUser('phpunit-inactive', 0, 1);
            $this->installUser('phpunit-not-portal', 1, 0);
            $this->installUser('', 1, 1);

            $this->assertSame(
                [['userid' => 'phpunit-offered', 'username' => 'Fixture Staff']],
                $this->recipients->offeredStaff()
            );
            $this->assertSame('phpunit-offered', $this->recipients->findForNewMessage('phpunit-offered'));
            $this->assertNull($this->recipients->findForNewMessage('phpunit-inactive'));
            $this->assertNull($this->recipients->findForNewMessage('phpunit-not-portal'));
            $this->assertNull($this->recipients->findForNewMessage(''));
            $this->assertNull($this->recipients->findForReply('', 'phpunit-patient'));
        });
    }

    #[Test]
    public function theFirstUserIsOfferedWhenThereAreNoPortalUsers(): void
    {
        $this->withoutTheSitesPortalUsers(function (): void {
            $firstUser = QueryUtils::fetchSingleValue('SELECT username FROM users WHERE id = 1', 'username');
            $this->assertIsString($firstUser);

            $this->assertSame([$firstUser], array_column($this->recipients->offeredStaff(), 'userid'));
            $this->assertSame($firstUser, $this->recipients->findForNewMessage($firstUser));
        });
    }

    /**
     * Never commits, so the site's own users are unchanged even if the test run is killed.
     *
     * @param callable(): void $checks
     */
    private function withoutTheSitesPortalUsers(callable $checks): void
    {
        $rollBack = new \RuntimeException('The checks are done; undo their writes');
        try {
            QueryUtils::inTransaction(function () use ($checks, $rollBack): never {
                QueryUtils::sqlStatementThrowException('UPDATE users SET portal_user = 0 WHERE portal_user = 1');
                $checks();
                throw $rollBack;
            });
        } catch (\RuntimeException $e) {
            if ($e !== $rollBack) {
                throw $e;
            }
        }
    }

    private function installUser(string $username, int $active, int $portalUser): void
    {
        QueryUtils::sqlInsert(
            <<<'SQL'
            INSERT INTO users (username, fname, lname, active, portal_user)
            VALUES (?, 'Fixture', 'Staff', ?, ?)
            SQL,
            [$username, $active, $portalUser]
        );
    }
}
