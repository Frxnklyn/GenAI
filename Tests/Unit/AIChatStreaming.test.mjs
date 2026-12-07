import {test} from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';

const sSource = await readFile(new URL('../../Facades/js/AIChatStreaming.js', import.meta.url), 'utf8');
const {readChatEvents, buildProgressMessage, createStreamingHandler} = await import(`data:text/javascript;base64,${Buffer.from(sSource).toString('base64')}`);
const oLabels = {thinking: 'Thinking', working: 'Working', completed: 'calls completed', running: 'Running tools', failed: 'failed', error: 'Interrupted', logId: 'Log-ID'};

test('SSE parser preserves split UTF-8, CRLF, multiline JSON and ignores heartbeats', async () => {
    const aBytes = new TextEncoder().encode(': heartbeat\r\n\r\nevent: result\r\ndata: {"text":\r\ndata: "Grüße"}\r\n\r\n');
    const oBody = new ReadableStream({start(oController) {
        for (const iByte of aBytes) oController.enqueue(Uint8Array.of(iByte));
        oController.close();
    }});
    const aEvents = [];
    await readChatEvents(oBody, (sEvent, oData) => aEvents.push([sEvent, oData]));
    assert.deepEqual(aEvents, [['result', {text: 'Grüße'}]]);
});

test('progress snapshots keep repeated invocations literal rather than interpreting markup', () => {
    const sMessage = buildProgressMessage({phase: 'thinking', completedToolCalls: 18, elapsedSeconds: 154}, [
        {name: 'ReadOrder', argumentsPreview: '<script>`', state: 'completed'},
        {name: 'ReadOrder', argumentsPreview: '2', state: 'running'}
    ], oLabels);
    assert.match(sMessage, /Thinking - 18 calls completed - 2m 34s/);
    assert.equal((sMessage.match(/ReadOrder/g) || []).length, 2);
    assert.match(sMessage, /`ReadOrder\(/);
    assert.match(sMessage, /<script>'/);
    assert.match(sMessage, /`ReadOrder\(2\)`/);
});

test('handler retains the last batch while thinking and replaces it with the terminal result', async () => {
    const fnFetch = globalThis.fetch;
    const aRendered = [];
    const aProgressStyles = [];
    let iClosed = 0;
    const domChat = {
        isConnected: true,
        shadowRoot: {querySelector: () => ({classList: {toggle: (_, bProgress) => aProgressStyles.push(bProgress)}})},
        requestInterceptor: (oDetails) => oDetails,
        addMessage: (oMessage) => aRendered.push(oMessage)
    };
    const aEvents = [
        ['status', {phase: 'thinking', completedToolCalls: 0, elapsedSeconds: 0}],
        ['temporary', {kind: 'tool_batch', calls: [{name: 'ReadOrder', argumentsPreview: '1', state: 'completed'}]}],
        ['status', {phase: 'thinking', completedToolCalls: 1, elapsedSeconds: 2}],
        ['temporary', {kind: 'tool_batch', calls: [{name: 'UpdateOrder', argumentsPreview: '1', state: 'running'}]}],
        ['result', {text: 'Done', conversation: 'saved', effects: [{effected_object: 'test.App.ORDER'}], additionalMessages: [{text: 'Warning'}]}]
    ];
    globalThis.fetch = async (_, oOptions) => {
        assert.equal(oOptions.headers.get('Accept'), 'text/event-stream');
        assert.equal(JSON.parse(oOptions.body).object, 'test.App.ORDER');
        return new Response(aEvents.map(([sEvent, oData]) => `event: ${sEvent}\ndata: ${JSON.stringify(oData)}\n\n`).join(''), {headers: {'Content-Type': 'text/event-stream'}});
    };
    try {
        await createStreamingHandler(domChat, {url: 'https://example.invalid', additionalBodyProps: {object: 'test.App.ORDER'}}, oLabels)(
            {messages: [{text: 'Go'}]},
            {onOpen() {}, onClose() {iClosed++;}, async onResponse(oMessage) {aRendered.push(oMessage);}, stopClicked: {}}
        );
        assert.match(aRendered[2].text, /ReadOrder/);
        assert.doesNotMatch(aRendered[3].text, /ReadOrder/);
        assert.match(aRendered[3].text, /UpdateOrder/);
        const oResult = aRendered.at(-2);
        assert.equal(oResult.text, 'Done');
        assert.equal(oResult.overwrite, true);
        assert.equal(oResult.conversation, 'saved');
        assert.equal(oResult.effects.length, 1);
        assert.equal(iClosed, 1);
        assert.equal(aRendered.at(-1).text, 'Warning');
        assert.deepEqual(aProgressStyles, [true, true, true, true, false]);
    } finally {
        globalThis.fetch = fnFetch;
    }
});

test('terminal errors overwrite progress while preserving conversation and refresh metadata', async () => {
    const fnFetch = globalThis.fetch;
    const aRendered = [];
    const domChat = {isConnected: true, requestInterceptor: (oDetails) => oDetails, addMessage() {}};
    globalThis.fetch = async () => new Response(
        'event: status\ndata: {"phase":"thinking","completedToolCalls":0,"elapsedSeconds":0}\n\n'
        + 'event: error\ndata: {"error":"Deadline reached","conversation":"saved","logId":"log","effects":[{"effected_object":"test.App.ORDER"}]}\n\n',
        {headers: {'Content-Type': 'text/event-stream'}}
    );
    try {
        await createStreamingHandler(domChat, {url: 'https://example.invalid'}, oLabels)(
            {messages: [{text: 'Go'}]}, {onOpen() {}, onClose() {}, async onResponse(oMessage) {aRendered.push(oMessage);}, stopClicked: {}}
        );
        assert.equal(aRendered.at(-1).text, 'Deadline reached\n\nLog-ID: log');
        assert.equal(aRendered.at(-1).overwrite, true);
        assert.equal(aRendered.at(-1).conversation, 'saved');
        assert.equal(aRendered.at(-1).effects.length, 1);
        assert.equal(aRendered.at(-1).error, undefined);
    } finally {
        globalThis.fetch = fnFetch;
    }
});

test('multipart uploads keep their body and context without a manually set content type', async () => {
    const fnFetch = globalThis.fetch;
    const oForm = new FormData();
    oForm.set('files', new Blob(['file content']), 'test.txt');
    const domChat = {isConnected: true, requestInterceptor: (oDetails) => {
        oDetails.body.set('conversation', 'saved');
        return oDetails;
    }, addMessage() {}};
    globalThis.fetch = async (_, oOptions) => {
        assert.equal(oOptions.body, oForm);
        assert.equal(oOptions.body.get('conversation'), 'saved');
        assert.equal(oOptions.body.get('files').name, 'test.txt');
        assert.equal(oOptions.headers.has('Content-Type'), false);
        return new Response('event: result\ndata: {"text":"Done"}\n\n', {headers: {'Content-Type': 'text/event-stream'}});
    };
    try {
        await createStreamingHandler(domChat, {url: 'https://example.invalid', headers: {'Content-Type': 'application/json'}}, oLabels)(
            oForm, {onOpen() {}, onClose() {}, async onResponse() {}, stopClicked: {}}
        );
    } finally {
        globalThis.fetch = fnFetch;
    }
});
