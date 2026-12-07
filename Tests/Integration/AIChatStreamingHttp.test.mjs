import {test} from 'node:test';
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {createServer as createSocketServer} from 'node:net';
import {spawn} from 'node:child_process';
import {fileURLToPath} from 'node:url';
import path from 'node:path';
import {readFile} from 'node:fs/promises';

const sRoot = fileURLToPath(new URL('../../', import.meta.url));
const sSource = await readFile(path.join(sRoot, 'Facades', 'js', 'AIChatStreaming.js'), 'utf8');
const {readChatEvents} = await import(`data:text/javascript;base64,${Buffer.from(sSource).toString('base64')}`);

test('HTTP stream survives over three minutes and heartbeats during a silent provider wait', {timeout: 240000}, async () => {
    const oProvider = createServer((oRequest, oResponse) => {
        const iDelay = Number(new URL(oRequest.url, 'http://localhost').searchParams.get('delay'));
        setTimeout(() => {
            oResponse.writeHead(200, {'Content-Type': 'application/json'});
            oResponse.end('{"text":"provider response"}');
        }, iDelay);
    });
    await new Promise((fnResolve) => oProvider.listen(0, '127.0.0.1', fnResolve));
    const oReservation = createSocketServer();
    await new Promise((fnResolve) => oReservation.listen(0, '127.0.0.1', fnResolve));
    const iPort = oReservation.address().port;
    await new Promise((fnResolve) => oReservation.close(fnResolve));
    const sProvider = `http://127.0.0.1:${oProvider.address().port}`;
    const oPhp = spawn(process.env.PHP_BINARY || 'php', [
        '-S', `127.0.0.1:${iPort}`, '-t', path.resolve(sRoot, '..', '..', '..'),
        path.join(sRoot, 'Tests', 'PHPUnit', 'Support', 'AiChatStreamingRouter.php')
    ], {env: {...process.env, GENAI_STREAM_TEST_PROVIDER: sProvider}, stdio: ['ignore', 'ignore', 'pipe']});
    let sErrors = '';
    oPhp.stderr.on('data', (aData) => {sErrors += aData;});
    const sUrl = `http://127.0.0.1:${iPort}`;
    try {
        let bReady = false;
        for (let iTry = 0; iTry < 50 && !bReady; iTry++) {
            try {bReady = (await fetch(`${sUrl}/ready`)).ok;}
            catch {await new Promise((fnResolve) => setTimeout(fnResolve, 100));}
        }
        assert.equal(bReady, true, sErrors);
        const fStarted = performance.now();
        const oResponse = await fetch(`${sUrl}/stream`, {method: 'POST', headers: {Accept: 'text/event-stream'}});
        let fLastFrame = fStarted;
        let fFirstFrame;
        let fMaxGap = 0;
        let iBatches = 0;
        let oResult;
        const aProviderHeartbeatTimes = [];
        const oReader = oResponse.body.getReader();
        const oObservedBody = new ReadableStream({async pull(oController) {
            const {value: aBytes, done: bDone} = await oReader.read();
            if (bDone) return oController.close();
            const fNow = performance.now();
            fFirstFrame ??= fNow;
            fMaxGap = Math.max(fMaxGap, fNow - fLastFrame);
            fLastFrame = fNow;
            if (new TextDecoder().decode(aBytes).includes(': heartbeat')) aProviderHeartbeatTimes.push(fNow - fStarted);
            oController.enqueue(aBytes);
        }});
        try {
            await readChatEvents(oObservedBody, (sEvent, oPayload) => {
                if (sEvent === 'temporary') iBatches++;
                if (sEvent === 'result') oResult = oPayload;
            });
        } catch (oError) {
            throw new Error(`${oError.message}\nPHP server output:\n${sErrors}`, {cause: oError});
        }
        assert.ok(performance.now() - fStarted >= 180000);
        assert.ok(fFirstFrame - fStarted < 2000, `First frame delayed: ${fFirstFrame - fStarted}ms`);
        assert.ok(fMaxGap < 12500, `Idle gap: ${fMaxGap}ms; ${sErrors}`);
        assert.ok(aProviderHeartbeatTimes.length >= 2, 'Silent provider wait did not produce heartbeats.');
        assert.equal(iBatches, 48);
        assert.equal(oResult.text, 'Final answer');
        assert.equal(oResult.conversation, 'test-conversation');
        console.log(JSON.stringify({durationMs: performance.now() - fStarted, firstFrameMs: fFirstFrame - fStarted, maxGapMs: fMaxGap, heartbeatCount: aProviderHeartbeatTimes.length}));
    } finally {
        oPhp.kill();
        await new Promise((fnResolve) => oProvider.close(fnResolve));
    }
});
