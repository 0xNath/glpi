<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace tests\units\Glpi\Kernel\Listener\ControllerListener;

use Glpi\Http\Attribute\ReadOnlySession;
use Glpi\Http\SessionManager;
use Glpi\Kernel\Listener\ControllerListener\CheckCsrfListener;
use Glpi\Kernel\Listener\ControllerListener\FirewallStrategyListener;
use Glpi\Kernel\Listener\ControllerListener\ReadOnlySessionListener;
use Glpi\Kernel\ListenersPriority;
use Glpi\Tests\GLPITestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ReadOnlySessionListenerTest extends GLPITestCase
{
    public function testPriorityRunsAfterSecurityListeners(): void
    {
        $priorities = ListenersPriority::CONTROLLER_LISTENERS_PRIORITIES;

        $this->assertArrayHasKey(ReadOnlySessionListener::class, $priorities);
        $this->assertLessThan(
            $priorities[CheckCsrfListener::class],
            $priorities[ReadOnlySessionListener::class]
        );
        $this->assertLessThan(
            $priorities[FirewallStrategyListener::class],
            $priorities[ReadOnlySessionListener::class]
        );
    }

    public function testWriteCloseIsSafeWhenNoSessionIsActive(): void
    {
        $this->assertNotSame(PHP_SESSION_ACTIVE, session_status());

        // Must be a no-op rather than throwing Safe\Exceptions\SessionException.
        Session::writeClose();

        $this->assertNotSame(PHP_SESSION_ACTIVE, session_status());
    }

    #[RunInSeparateProcess]
    public function testClosesSessionForReadOnlyController(): void
    {
        $this->startTempSession(Session::NORMAL_MODE);

        $controller = new class {
            #[ReadOnlySession]
            public function __invoke(): Response
            {
                return new Response();
            }
        };

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            Request::create('/User/InfoCard/1', 'GET'),
            HttpKernelInterface::MAIN_REQUEST
        );

        (new ReadOnlySessionListener(new SessionManager()))->onKernelController($event);

        $this->assertSame(PHP_SESSION_NONE, session_status());
        // Session values remain readable in memory after closing the lock.
        $this->assertSame('ok', $_SESSION['test_marker']);
    }

    #[RunInSeparateProcess]
    public function testKeepsSessionOpenWithoutAttribute(): void
    {
        $this->startTempSession(Session::NORMAL_MODE);

        $controller = new class {
            public function __invoke(): Response
            {
                return new Response();
            }
        };

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            Request::create('/front/ticket.form.php', 'GET'),
            HttpKernelInterface::MAIN_REQUEST
        );

        (new ReadOnlySessionListener(new SessionManager()))->onKernelController($event);

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        session_write_close();
    }

    #[RunInSeparateProcess]
    public function testKeepsSessionOpenOnSubRequest(): void
    {
        $this->startTempSession(Session::NORMAL_MODE);

        $controller = new class {
            #[ReadOnlySession]
            public function __invoke(): Response
            {
                return new Response();
            }
        };

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            Request::create('/User/InfoCard/1', 'GET'),
            HttpKernelInterface::SUB_REQUEST
        );

        (new ReadOnlySessionListener(new SessionManager()))->onKernelController($event);

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        session_write_close();
    }

    #[RunInSeparateProcess]
    public function testKeepsSessionOpenInDebugMode(): void
    {
        $this->startTempSession(Session::DEBUG_MODE);

        $controller = new class {
            #[ReadOnlySession]
            public function __invoke(): Response
            {
                return new Response();
            }
        };

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            $controller,
            Request::create('/User/InfoCard/1', 'GET'),
            HttpKernelInterface::MAIN_REQUEST
        );

        (new ReadOnlySessionListener(new SessionManager()))->onKernelController($event);

        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
        session_write_close();
    }

    private function startTempSession(int $mode): void
    {
        $dir = sys_get_temp_dir() . '/glpi_ro_sess_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        session_save_path($dir);
        session_start(['use_cookies' => false]);
        $_SESSION['glpi_use_mode'] = $mode;
        $_SESSION['test_marker'] = 'ok';
        $this->assertSame(PHP_SESSION_ACTIVE, session_status());
    }
}
