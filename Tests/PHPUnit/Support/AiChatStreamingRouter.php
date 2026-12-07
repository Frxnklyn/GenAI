<?php
use axenox\GenAI\Events\OnAiRequestWaitEvent;
use axenox\GenAI\DataConnectors\OpenAiConnector;
use axenox\GenAI\Facades\AiChatFacade\StreamingResponseBody;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Facades\AbstractHttpFacade\HttpRequestHandler;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/vendor/axenox/genai/Facades/js/')
    || str_starts_with($path, '/vendor/axenox/markian/dist/')
    || str_starts_with($path, '/vendor/npm-asset/deep-chat/dist/')
    || str_starts_with($path, '/vendor/npm-asset/pele/dist/')) {
    return false;
}
if ($path === '/ready') {
    echo 'ready';
    return;
}
if ($path === '/ui') {
    header('Content-Type: text/html');
    echo <<<'HTML'
<!doctype html><html><head><title>GenAI streaming regression</title>
<style>
/* Exercise facade part overrides, including the important font size used by jEasyUI. */
deep-chat.exf-aichat::part(markdown-body) {font-size: 14px !important;}
deep-chat.exf-aichat::part(markdown-reply) {color: #000;}
</style></head><body>
<deep-chat id="chat" class="exf-aichat" remarkable='{"exfMarkian":true}' requestBodyLimits='{"maxMessages":1}'></deep-chat>
<script type="module">
import {createStreamingHandler} from '/vendor/axenox/genai/Facades/js/AIChatStreaming.js';
await import('/vendor/axenox/genai/Facades/js/AIChatMarkdown.js');
await customElements.whenDefined('deep-chat');
const chat = document.getElementById('chat');
const labels = {thinking:'Thinking',working:'Working',completed:'calls completed',running:'Running tools',failed:'failed',error:'Interrupted',logId:'Log-ID'};
const connect = {url:'/stream?quick=1',method:'POST'};
chat.requestInterceptor = details => details;
chat.responseInterceptor = message => message;
chat.connect = {...connect,stream:true,handler:createStreamingHandler(chat,connect,labels)};
chat.onMessage = ({message}) => { window.finalMessage = message; };
</script></body></html>
HTML;
    return;
}
if ($path !== '/stream') {
    http_response_code(404);
    return;
}

$provider = getenv('GENAI_STREAM_TEST_PROVIDER');
if (! is_string($provider) || ! str_starts_with($provider, 'http://127.0.0.1:')) {
    throw new RuntimeException('The test provider must be a loopback URL.');
}
$quick = isset($_GET['quick']);
// GenericAssistant normally sets its prompt deadline plus persistence grace time.
set_time_limit(240);
while (ob_get_level() > 0) {
    ob_end_flush();
}
$body = new StreamingResponseBody(function (StreamingResponseBody $stream) use ($provider, $quick) : void {
    $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'stream-http-test']);
    $connector = new OpenAiConnector(new DataConnectorSelector($workbench, OpenAiConnector::class));
    (new ReflectionMethod(OpenAiConnector::class, 'setClient'))->invoke($connector, new Client());
    $listener = static function (OnAiRequestWaitEvent $event) use ($stream) : void {
        $event->setHeartbeatCallback(static function () use ($stream) : void {
            $stream->heartbeat();
        });
    };
    $workbench->eventManager()->addListener(OnAiRequestWaitEvent::getEventName(), $listener);
    $started = hrtime(true) / 1e9;
    try {
        $stream->emit('status', ['phase' => 'thinking', 'completedToolCalls' => 0, 'elapsedSeconds' => 0]);
        (new ReflectionMethod(OpenAiConnector::class, 'sendRequest'))->invoke(
            $connector, new Request('POST', $provider . ($quick ? '?delay=30' : '?delay=22000')), hrtime(true) / 1e9 + 30
        );
        for ($index = 0; $index < ($quick ? 3 : 24); $index++) {
            $calls = [
                ['name' => 'ReadOrder', 'argumentsPreview' => (string) $index, 'state' => 'running'],
                ['name' => 'ReadOrder', 'argumentsPreview' => (string) ($index + 1), 'state' => 'running']
            ];
            $stream->emit('temporary', ['kind' => 'tool_batch', 'calls' => $calls]);
            usleep($quick ? 600000 : 50000);
            $calls[0]['state'] = $calls[1]['state'] = 'completed';
            $stream->emit('temporary', ['kind' => 'tool_batch', 'calls' => $calls]);
            $stream->emit('status', [
                'phase' => 'thinking', 'completedToolCalls' => ($index + 1) * 2,
                'elapsedSeconds' => (int) (hrtime(true) / 1e9 - $started)
            ]);
            (new ReflectionMethod(OpenAiConnector::class, 'sendRequest'))->invoke(
                $connector, new Request('POST', $provider . ($quick ? '?delay=600' : '?delay=7000')), hrtime(true) / 1e9 + 10
            );
        }
        $stream->emit('result', [
            'text' => 'Final answer', 'conversation' => 'test-conversation', 'additionalMessages' => [], 'effects' => []
        ]);
    } finally {
        $workbench->eventManager()->removeListener(OnAiRequestWaitEvent::getEventName(), $listener);
    }
});
$fallback = new class implements \Psr\Http\Server\RequestHandlerInterface {
    /**
     * This fixture only exercises response emission, not request routing.
     */
    public function handle(\Psr\Http\Message\ServerRequestInterface $request) : \Psr\Http\Message\ResponseInterface
    {
        throw new RuntimeException('The fixture has no fallback route.');
    }
};
(new HttpRequestHandler($fallback))->send(new Response(200, ['Content-Type' => 'text/event-stream'], $body));
