<?php
/**
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace notamedia\sentry;

use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\Integration\ExceptionListenerIntegration;
use Sentry\Integration\FatalErrorListenerIntegration;
use Sentry\Integration\IntegrationInterface;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\Scope;
use Throwable;
use Yii;
use yii\helpers\ArrayHelper;
use yii\log\Logger;
use yii\log\Target;
use yii\web\Request;
use yii\web\User;

/**
 * SentryTarget routes Yii2 log messages to Sentry as individual events.
 *
 * Add this target to the log component configuration:
 *
 * ```php
 * 'log' => [
 *     'targets' => [
 *         [
 *             'class'         => 'notamedia\sentry\SentryTarget',
 *             'dsn'           => 'https://key@sentry.io/project',
 *             'levels'        => ['error', 'warning'],
 *             'context'       => true,
 *             'clientOptions' => ['release' => 'my-app@1.0.0'],
 *         ],
 *     ],
 * ],
 * ```
 *
 * @see https://sentry.io
 */
class SentryTarget extends Target
{
    /**
     * @var string|null Sentry DSN. Required; events are silently dropped when null.
     */
    public $dsn;
    /**
     * @var array Additional options passed directly to ClientBuilder::create().
     *            See https://docs.sentry.io/platforms/php/configuration/options/
     */
    public $clientOptions = [];
    /**
     * @var bool Whether to append Yii's context block (session, $_SERVER, etc.)
     *           as extra data on each event. Defaults to true.
     */
    public $context = true;
    /**
     * @var callable|null Optional callback to transform the extra data array
     *                    before it is attached to the Sentry event.
     *                    Signature: function (mixed $text, array $extra): array
     */
    public $extraCallback;

    /**
     * Builds and registers the Sentry client with the global SDK hub.
     *
     * Yii properties ($dsn, $clientOptions, etc.) are populated by
     * parent::__construct() before the client is built, so they are
     * available here via $this.
     *
     * The three default listener integrations are stripped from the
     * integration list so that PHP's error handler and Yii's exception
     * handler are not replaced by the SDK. Errors and exceptions reach
     * Sentry exclusively through Target::export().
     *
     * @param array $config Yii component configuration array.
     */
    public function __construct($config = [])
    {
        parent::__construct($config);

        $userOptions = array_merge(['dsn' => $this->dsn], $this->clientOptions);
        $builder = ClientBuilder::create($userOptions);

        $options = $builder->getOptions();
        $options->setIntegrations(static function (array $integrations) {
            // Strip listeners that would hijack PHP/Yii error handling.
            return array_filter($integrations, static function (IntegrationInterface $integration): bool {
                if ($integration instanceof ErrorListenerIntegration) {
                    return false;
                }
                if ($integration instanceof ExceptionListenerIntegration) {
                    return false;
                }
                if ($integration instanceof FatalErrorListenerIntegration) {
                    return false;
                }

                return true;
            });
        });

        SentrySdk::init()->bindClient($builder->getClient());
    }

    /**
     * Suppresses the default Yii context block on log messages.
     *
     * The parent implementation appends a plain-text dump of $_SERVER,
     * session data, POST variables, etc. to every message. Sentry already
     * captures HTTP context through its own request integration, so
     * appending it again here would clutter each event with duplicated,
     * unstructured text.
     *
     * The context data is still available via $this->context and
     * parent::getContextMessage() when explicitly requested in export().
     *
     * @return string Always empty — context is attached as structured extra data instead.
     */
    protected function getContextMessage()
    {
        return '';
    }

    /**
     * Sends each queued log message to Sentry as a separate event.
     *
     * Request IP and authenticated user ID are resolved once per batch
     * (not per message) because they cannot change within a single export.
     *
     * Each message is dispatched inside its own Sentry scope so that tags,
     * extra data, and user context are fully isolated between events.
     *
     * Accepted $text formats:
     *  - string or Throwable : used directly as message text / exception
     *  - array['msg']        : event message (overridden by 'message' if both present)
     *  - array['message']    : event message
     *  - array['tags']       : merged into event tags alongside the category tag
     *  - array['exception']  : Throwable attached as EventHint on a message event
     *  - remaining array keys: attached as Sentry "extra" data
     */
    public function export()
    {
        $userData = [];

        $request = Yii::$app->getRequest();
        $ipAddress = $request instanceof Request ? $request->getUserIP() : null;
        if ($ipAddress) {
            $userData['ip_address'] = $ipAddress;
        }

        try {
            /** @var User $user */
            $user = Yii::$app->has('user', true) ? Yii::$app->get('user', false) : null;
            if ($user && ($identity = $user->getIdentity(false))) {
                $userData['id'] = $identity->getId();
            }
        } catch (Throwable $e) {}

        foreach ($this->messages as $message) {
            [$text, $level, $category] = $message;

            $data = [
                'message' => '',
                'tags' => ['category' => $category],
                'extra' => [],
                'userData' => $userData,
            ];

            \Sentry\withScope(function (Scope $scope) use ($text, $level, $data) {
                if (is_array($text)) {
                    if (isset($text['msg'])) {
                        $data['message'] = (string)$text['msg'];
                        unset($text['msg']);
                    }
                    if (isset($text['message'])) {
                        $data['message'] = (string)$text['message'];
                        unset($text['message']);
                    }

                    if (isset($text['tags'])) {
                        $data['tags'] = ArrayHelper::merge($data['tags'], $text['tags']);
                        unset($text['tags']);
                    }

                    if (isset($text['exception']) && $text['exception'] instanceof Throwable) {
                        $data['exception'] = $text['exception'];
                        unset($text['exception']);
                    }

                    $data['extra'] = $text;
                } else {
                    $data['message'] = (string) $text;
                }

                if ($this->context) {
                    $data['extra']['context'] = parent::getContextMessage();
                }

                $data = $this->runExtraCallback($text, $data);

                $scope->setUser($data['userData']);
                foreach ($data['extra'] as $key => $value) {
                    $scope->setExtra((string) $key, $value);
                }
                foreach ($data['tags'] as $key => $value) {
                    if ($value) {
                        $scope->setTag($key, $value);
                    }
                }

                if ($text instanceof Throwable) {
                    \Sentry\captureException($text);
                } else {
                    $event = Event::createEvent();
                    $event->setMessage($data['message']);
                    $event->setLevel($this->getLogLevel($level));

                    $hint = isset($data['exception']) ? EventHint::fromArray(['exception' => $data['exception']]) : null;
                    \Sentry\captureEvent($event, $hint);
                }
            });
        }
    }

    /**
     * Applies the extraCallback to the assembled event data if one is configured.
     *
     * The callback receives $text (with structural keys already stripped from
     * array messages) and the current $extra array, and must return the
     * (possibly modified) $extra array.
     *
     * @param mixed $text  The original log text (string, array, or Throwable).
     * @param array $data  The assembled event data array including 'extra'.
     *
     * @return array The event data array, with 'extra' replaced by the callback's return value.
     */
    public function runExtraCallback($text, $data)
    {
        if (is_callable($this->extraCallback)) {
            $data['extra'] = call_user_func($this->extraCallback, $text, $data['extra'] ?? []);
        }

        return $data;
    }

    /**
     * Maps a Yii2 log level integer to the corresponding Sentry Severity.
     *
     * Yii profile levels (LEVEL_PROFILE, LEVEL_PROFILE_BEGIN, LEVEL_PROFILE_END)
     * are mapped to 'debug' because they represent timing instrumentation, not
     * application events that warrant higher-severity Sentry grouping.
     *
     * @param int $level One of the Logger::LEVEL_* constants.
     *
     * @return Severity
     */
    protected function getLogLevel($level): Severity
    {
        switch ($level) {
            case Logger::LEVEL_PROFILE:
            case Logger::LEVEL_PROFILE_BEGIN:
            case Logger::LEVEL_PROFILE_END:
            case Logger::LEVEL_TRACE:
                return Severity::debug();
            case Logger::LEVEL_WARNING:
                return Severity::warning();
            case Logger::LEVEL_ERROR:
                return Severity::error();
            case Logger::LEVEL_INFO:
            default:
                return Severity::info();
        }
    }
}
