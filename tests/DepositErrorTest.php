<?php

/**
 * @file plugins/generic/crossref/tests/DepositErrorTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DepositErrorTest
 *
 * @brief A deposit that fails never leaves the DOIs "Submitted": no answer (DNS, timeout),
 *        a refused login, an error from Crossref or an answer that cannot be read all end
 *        in an error status with the message.
 */

namespace APP\plugins\generic\crossref\tests;

use APP\plugins\generic\crossref\CrossrefExportPlugin;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PKP\config\Config;
use PKP\core\Registry;
use PKP\doi\Doi;
use PKP\tests\PKPTestCase;

class DepositErrorTest extends PKPTestCase
{
    protected function getMockedRegistryKeys(): array
    {
        return [...parent::getMockedRegistryKeys(), self::MOCKED_GUZZLE_CLIENT_NAME];
    }

    /** The export plugin with the answer given, recording the status it would save. */
    protected function deposit(\Throwable|Response $answer): array
    {
        if (Config::getVar('general', 'sandbox', false)) {
            $this->markTestSkipped('The installation is in sandbox mode: no deposit is attempted.');
        }
        // A variable: Registry::set() takes the value by reference on OMP 3.4.
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]);
        Registry::set(self::MOCKED_GUZZLE_CLIENT_NAME, $client);

        $plugin = new class () extends CrossrefExportPlugin {
            public array $saved = [];

            public function __construct()
            {
            }

            public function getSetting($contextId, $name)
            {
                return $name === 'testMode' ? false : 'x';
            }

            public function isTestMode($context)
            {
                return false;
            }

            public function updateDepositStatus($context, $object, $status, $batchId = null, $failedMsg = null, $successMsg = null)
            {
                $this->saved[] = ['status' => $status, 'batchId' => $batchId, 'failedMsg' => $failedMsg];
            }
        };
        $context = new class () {
            public function getId()
            {
                return 1;
            }
        };
        $file = tempnam(sys_get_temp_dir(), 'crossref');
        file_put_contents($file, '<doi_batch/>');
        try {
            $result = $plugin->depositXML([], $context, $file);
        } finally {
            unlink($file);
        }
        return [$result, $plugin->saved];
    }

    public function testNoAnswerIsAnError(): void
    {
        [$result, $saved] = $this->deposit(new ConnectException('Could not resolve host: doi.crossref.org', new Request('POST', 'https://doi.crossref.org/servlet/deposit')));
        $this->assertIsArray($result);
        $this->assertCount(1, $saved);
        $this->assertSame(Doi::STATUS_ERROR, $saved[0]['status']);
        $this->assertStringContainsString('Could not resolve host', (string) $saved[0]['failedMsg']);
    }

    public function testARefusedLoginIsAnErrorWithItsMessage(): void
    {
        [$result, $saved] = $this->deposit(new Response(401, [], 'Unauthorized'));
        $this->assertSame(Doi::STATUS_ERROR, $saved[0]['status']);
        $this->assertStringContainsString(__('plugins.importexport.crossref.export.error.unauthorized'), (string) $saved[0]['failedMsg']);
    }

    public function testAnAnswerThatCannotBeReadIsAnError(): void
    {
        [$result, $saved] = $this->deposit(new Response(200, [], '<html>maintenance</html>'));
        $this->assertIsArray($result);
        $this->assertSame(Doi::STATUS_ERROR, $saved[0]['status']);
        $this->assertSame('<html>maintenance</html>', $saved[0]['failedMsg']);
    }

    public function testAnErrorFromCrossrefKeepsItsBatch(): void
    {
        $body = '<?xml version="1.0"?><doi_batch_diagnostic><batch_id>123</batch_id><msg>Bad file</msg></doi_batch_diagnostic>';
        [$result, $saved] = $this->deposit(new Response(403, [], $body));
        $this->assertSame(Doi::STATUS_ERROR, $saved[0]['status']);
        $this->assertSame('123', $saved[0]['batchId']);
        $this->assertStringStartsWith('Bad file', (string) $saved[0]['failedMsg']);
    }
}
