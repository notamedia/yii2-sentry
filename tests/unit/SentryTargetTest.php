<?php

namespace notamedia\sentry\tests\unit;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventId;
use Sentry\Severity;
use yii\log\Logger;
use ReflectionClass;
use RuntimeException;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use Codeception\Test\Unit;
use Sentry\ClientInterface;
use notamedia\sentry\SentryTarget;
use tests\models\User as TestUser;
use Yii;
use yii\web\Request;

/**
 * Unit-tests for SentryTarget
 */
class SentryTargetTest extends Unit
{
    /** @var array test messages */
    protected $messages = [
        ['test', Logger::LEVEL_INFO, 'test', 1481513561.197593, []],
        ['test 2', Logger::LEVEL_INFO, 'test 2', 1481513572.867054, []]
    ];

    /**
     * Testing method getContextMessage()
     * - returns empty string ''
     * @see SentryTarget::getContextMessage
     */
    public function testGetContextMessage()
    {
        $class = new ReflectionClass(SentryTarget::className());
        $method = $class->getMethod('getContextMessage');
        $method->setAccessible(true);

        $sentryTarget = new SentryTarget();
        $result = $method->invokeArgs($sentryTarget, []);

        $this->assertEmpty($result);
    }

    /**
     * Verifies that a Throwable passed via the 'exception' key of an array
     * message is forwarded to Sentry as an EventHint, allowing Sentry to
     * render a full stack trace even though the exception was caught and not
     * re-thrown.
     *
     * @see SentryTarget::export
     */
    public function testExceptionPassing()
    {
        $sentryTarget = $this->getConfiguredSentryTarget();

        $logData = [
            'message' => 'This exception was caught, but still needs to be reported',
            'exception' => new RuntimeException('Package loss detected'),
            'something_extra' => ['foo' => 'bar'],
        ];

        $messageWasSent = false;

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('captureEvent')
            ->willReturnCallback(function (Event $event, ?EventHint $hint = null, ?Scope $scope = null) use ($logData, &$messageWasSent): ?EventId {
                $messageWasSent = true;
                $this->assertSame($logData['exception'], $hint->exception);
                $this->assertSame($logData['message'], $event->getMessage());

                return EventId::generate();
            });

        SentrySdk::getCurrentHub()->bindClient($client);

        $sentryTarget->collect([[$logData, Logger::LEVEL_INFO, 'application', 1481513561.197593, []]], true);
        $this->assertTrue($messageWasSent);
    }

    public function testEventHintIsOmittedWithoutException()
    {
        $sentryTarget = $this->getConfiguredSentryTarget();
        $messageWasSent = false;

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('captureEvent')
            ->willReturnCallback(function (Event $event, ?EventHint $hint = null, ?Scope $scope = null) use (&$messageWasSent): ?EventId {
                $messageWasSent = true;
                $this->assertNull($hint);

                return EventId::generate();
            });

        SentrySdk::getCurrentHub()->bindClient($client);

        $sentryTarget->collect([['Plain message', Logger::LEVEL_INFO, 'application', 1481513561.197593, []]], true);
        $this->assertTrue($messageWasSent);
    }

    public function testThrowableMessageIsCapturedAsException()
    {
        $sentryTarget = $this->getConfiguredSentryTarget();
        $exception = new RuntimeException('Package loss detected');
        $messageWasSent = false;

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())
            ->method('captureEvent');
        $client->expects($this->once())
            ->method('captureException')
            ->willReturnCallback(function (RuntimeException $capturedException, ?Scope $scope = null, ?EventHint $hint = null) use ($exception, &$messageWasSent): ?EventId {
                $messageWasSent = true;
                $this->assertSame($exception, $capturedException);

                return EventId::generate();
            });

        SentrySdk::getCurrentHub()->bindClient($client);

        $sentryTarget->collect([[$exception, Logger::LEVEL_INFO, 'application', 1481513561.197593, []]], true);
        $this->assertTrue($messageWasSent);
    }

    public function testUserAndIpContextIsAppliedToEveryEventInExportBatch()
    {
        Yii::$app->set('request', new class extends Request {
            public $calls = 0;

            public function getUserIP()
            {
                $this->calls++;
                return '127.0.0.42';
            }
        });
        Yii::$app->set('user', [
            'class' => \yii\web\User::class,
            'identityClass' => TestUser::class,
            'enableSession' => false,
        ]);
        Yii::$app->get('user')->setIdentity(new TestUser(['id' => 42]));

        $sentryTarget = $this->getConfiguredSentryTarget();
        $capturedUsers = [];

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))
            ->method('captureEvent')
            ->willReturnCallback(function (Event $event, ?EventHint $hint = null, ?Scope $scope = null) use (&$capturedUsers): ?EventId {
                $capturedUsers[] = $this->normalizeUserData($this->readScopeData($scope, 'user'));

                return EventId::generate();
            });

        SentrySdk::getCurrentHub()->bindClient($client);

        $sentryTarget->collect($this->messages, false);
        $sentryTarget->export();

        $this->assertCount(2, $capturedUsers);
        foreach ($capturedUsers as $userData) {
            $this->assertSame(42, $userData['id']);
            $this->assertSame('127.0.0.42', $userData['ip_address']);
        }
        $this->assertSame(1, Yii::$app->getRequest()->calls);
    }

    public function testStructuredArrayMessageSetsTagsExtraAndCallbackData()
    {
        $sentryTarget = $this->getConfiguredSentryTarget();
        $sentryTarget->context = false;
        $sentryTarget->extraCallback = static function ($text, array $extra): array {
            $extra['callback'] = 'called';
            $extra['saw_message_key'] = array_key_exists('message', $text);

            return $extra;
        };

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('captureEvent')
            ->willReturnCallback(function (Event $event, ?EventHint $hint = null, ?Scope $scope = null): ?EventId {
                $tags = $this->readScopeData($scope, 'tags');
                $extra = $this->readScopeData($scope, 'extra');

                $this->assertSame('application', $tags['category']);
                $this->assertSame('checkout', $tags['feature']);
                $this->assertSame(['foo' => 'bar'], $extra['something_extra']);
                $this->assertSame('called', $extra['callback']);
                $this->assertFalse($extra['saw_message_key']);
                $this->assertArrayNotHasKey('context', $extra);

                return EventId::generate();
            });

        SentrySdk::getCurrentHub()->bindClient($client);

        $sentryTarget->collect([[
            [
                'message' => 'Checkout failed',
                'tags' => ['feature' => 'checkout'],
                'something_extra' => ['foo' => 'bar'],
            ],
            Logger::LEVEL_INFO,
            'application',
            1481513561.197593,
            [],
        ]], true);
    }

    /**
     * Provides (expectedMessage, loggedMessage) pairs covering all supported
     * message formats: plain string, array with 'msg', array with 'message',
     * and array with both ('message' takes precedence over 'msg').
     *
     * @return \Generator
     */
    public function messageDataProvider()
    {
        $msg = 'A message';

        yield [$msg, $msg];

        yield [$msg, ['msg' => $msg]];

        yield [$msg, ['message' => $msg]];

        yield [$msg, ['message' => $msg, 'msg' => 'Ignored']];
    }

    /**
     * Verifies that all supported message formats produce the correct event
     * message text when captured by Sentry.
     *
     * @dataProvider messageDataProvider
     *
     * @param string       $expectedMessageText The text that must appear on the Sentry event.
     * @param string|array $loggedMessage        The value passed to Yii::log / collect().
     */
    public function testMessageConverting($expectedMessageText, $loggedMessage)
    {
        $sentryTarget = $this->getConfiguredSentryTarget();
        $messageWasSent = false;

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
               ->method('captureEvent')
               ->willReturnCallback(function (Event $event, ?EventHint $hint = null, ?Scope $scope = null) use ($expectedMessageText, &$messageWasSent): ?EventId {
                   $messageWasSent = true;
                   $this->assertSame($expectedMessageText, $event->getMessage());

                   return EventId::generate();
               });

        SentrySdk::getCurrentHub()->bindClient($client);

        $sentryTarget->collect([[$loggedMessage, Logger::LEVEL_INFO, 'application', 1481513561.197593, []]], true);
        $this->assertTrue($messageWasSent);
    }

    /**
     * Verifies that collect() accumulates messages onto the target without
     * flushing them when $final is false.
     *
     * @see SentryTarget::collect
     */
    public function testCollect()
    {
        $sentryTarget = $this->getConfiguredSentryTarget();

        $sentryTarget->collect($this->messages, false);
        $this->assertEquals(count($this->messages), count($sentryTarget->messages));
    }

    /**
     * Verifies export() behaviour:
     * - collect($messages, true) flushes and clears the message queue
     * - collect($messages, false) followed by export() sends events but
     *   leaves the message queue intact (clearing is the dispatcher's job)
     *
     * @see SentryTarget::export
     */
    public function testExport()
    {
        $sentryTarget = $this->getConfiguredSentryTarget();

        // Final collect flushes immediately and empties the queue.
        $sentryTarget->collect($this->messages, true);
        $this->assertEmpty($sentryTarget->messages);

        // Non-final collect accumulates; export() sends without clearing.
        $sentryTarget->collect($this->messages, false);
        $sentryTarget->export();
        $this->assertEquals(count($this->messages), count($sentryTarget->messages));
    }

    public function logLevelDataProvider()
    {
        yield [Logger::LEVEL_PROFILE, Severity::debug()];
        yield [Logger::LEVEL_PROFILE_BEGIN, Severity::debug()];
        yield [Logger::LEVEL_PROFILE_END, Severity::debug()];
        yield [Logger::LEVEL_TRACE, Severity::debug()];
        yield [Logger::LEVEL_WARNING, Severity::warning()];
        yield [Logger::LEVEL_ERROR, Severity::error()];
        yield [Logger::LEVEL_INFO, Severity::info()];
        yield [0, Severity::info()];
    }

    /**
     * @dataProvider logLevelDataProvider
     */
    public function testLogLevelMapping($yiiLevel, Severity $expectedSeverity)
    {
        $class = new ReflectionClass(SentryTarget::className());
        $method = $class->getMethod('getLogLevel');
        $method->setAccessible(true);

        $this->assertEquals($expectedSeverity, $method->invokeArgs(new SentryTarget(), [$yiiLevel]));
    }

    /**
     * Returns configured SentryTarget object
     *
     * @return SentryTarget
     * @throws \yii\base\InvalidConfigException
     */
    protected function getConfiguredSentryTarget()
    {
        $sentryTarget = new SentryTarget();
        $sentryTarget->exportInterval = 100;
        $sentryTarget->setLevels(Logger::LEVEL_INFO);
        return $sentryTarget;
    }

    private function readScopeData(?Scope $scope, string $name)
    {
        $this->assertNotNull($scope);

        $methods = [
            'extra' => 'getExtras',
            'tags' => 'getTags',
            'user' => 'getUser',
        ];

        if (isset($methods[$name]) && method_exists($scope, $methods[$name])) {
            return $scope->{$methods[$name]}();
        }

        $class = new ReflectionClass($scope);
        foreach ([$name, $name . 's'] as $propertyName) {
            if ($class->hasProperty($propertyName)) {
                $property = $class->getProperty($propertyName);
                $property->setAccessible(true);

                return $property->getValue($scope);
            }
        }

        $this->fail(sprintf('Unable to read "%s" from Sentry scope.', $name));
    }

    private function normalizeUserData($userData): array
    {
        if (is_array($userData)) {
            return $userData;
        }

        if (is_object($userData) && method_exists($userData, 'toArray')) {
            return $userData->toArray();
        }

        $normalized = [];
        if (is_object($userData) && method_exists($userData, 'getId')) {
            $normalized['id'] = $userData->getId();
        }
        if (is_object($userData) && method_exists($userData, 'getIpAddress')) {
            $normalized['ip_address'] = $userData->getIpAddress();
        }

        return $normalized;
    }

}
