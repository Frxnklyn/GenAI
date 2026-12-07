/**
 * Reads SSE frames independently of HTTP chunk boundaries, including CRLF and split UTF-8 text.
 */
export async function readChatEvents(oBody, fnEvent) {
    const oReader = oBody.getReader();
    const oDecoder = new TextDecoder();
    let sBuffer = '';
    async function dispatchFrames(bFinal = false) {
        let oMatch;
        while ((oMatch = /\r?\n\r?\n/.exec(sBuffer))) {
            const sFrame = sBuffer.slice(0, oMatch.index);
            sBuffer = sBuffer.slice(oMatch.index + oMatch[0].length);
            let sEvent = 'message';
            const aData = [];
            for (const sLine of sFrame.split(/\r?\n/)) {
                if (sLine.startsWith('event:')) sEvent = sLine.slice(6).trim();
                if (sLine.startsWith('data:')) aData.push(sLine.slice(5).replace(/^ /, ''));
            }
            if (aData.length) await fnEvent(sEvent, JSON.parse(aData.join('\n')));
        }
        if (bFinal && sBuffer.trim()) throw new Error('Incomplete AI chat event frame.');
    }
    try {
        while (true) {
            const {value: aBytes, done: bDone} = await oReader.read();
            sBuffer += bDone ? oDecoder.decode() : oDecoder.decode(aBytes, {stream: true});
            await dispatchFrames(bDone);
            if (bDone) break;
        }
    } finally {
        oReader.releaseLock();
    }
}

/**
 * Renders a complete replacement snapshot; tool names and argument previews remain literal code.
 */
export function buildProgressMessage(oStatus, aCalls, oLabels) {
    const iSeconds = Math.max(0, Math.floor(oStatus.elapsedSeconds));
    const sPhase = oStatus.phase === 'tools' ? oLabels.working : oLabels.thinking;
    const sSummary = `${sPhase} - ${oStatus.completedToolCalls} ${oLabels.completed} - ${Math.floor(iSeconds / 60)}m ${iSeconds % 60}s`;
    const aLines = aCalls.map((oCall) => {
        const sInvocation = `${oCall.name}(${oCall.argumentsPreview})`.replace(/`/g, "'").replace(/[\r\n]/g, ' ');
        const sState = oCall.state === 'failed' ? ` - ${oLabels.failed}` : '';
        return `- \`${sInvocation}\`${sState}`;
    });
    return aLines.length ? `${sSummary}\n\n${oLabels.running}:\n${aLines.join('\n')}` : sSummary;
}

/**
 * Adapts platform progress events to DeepChat's native overwrite streaming and terminal metadata.
 */
export function createStreamingHandler(domChat, oConnect, oLabels) {
    return async (oBody, oSignals) => {
        const oAbort = new AbortController();
        let bTerminal = false;
        let bStopped = false;
        let bOpened = false;
        let aCalls = [];
        let oStatus = {phase: 'thinking', completedToolCalls: 0, elapsedSeconds: 0};
        let fStatusReceivedAt = performance.now();
        let iTimer;
        let oRender = Promise.resolve();
        const fnStyleProgress = (bProgress) => {
            domChat.shadowRoot?.querySelector('.streamed-message')?.classList.toggle('exf-aichat-progress', bProgress);
        };
        const fnRenderProgress = () => {
            if (bTerminal || bStopped || !domChat.isConnected) return oRender;
            const oSnapshot = {...oStatus, elapsedSeconds: oStatus.elapsedSeconds + (performance.now() - fStatusReceivedAt) / 1000};
            oRender = oRender.then(async () => {
                await oSignals.onResponse({
                    text: buildProgressMessage(oSnapshot, aCalls, oLabels),
                    role: 'ai',
                    overwrite: true,
                    custom: {exfProgress: true}
                });
                fnStyleProgress(true);
            });
            return oRender;
        };
        const fnFinish = async (oPayload, bError) => {
            bTerminal = true;
            clearInterval(iTimer);
            await oRender;
            const aAdditional = Array.isArray(oPayload.additionalMessages) ? oPayload.additionalMessages : [];
            const oMessage = {...oPayload, role: 'ai', overwrite: true};
            if (bError) {
                oMessage.text = oPayload.error || oPayload.errorMessage || oLabels.error;
                if (oPayload.logId) oMessage.text += `\n\n${oLabels.logId}: ${oPayload.logId}`;
                delete oMessage.error;
                delete oMessage.errorMessage;
            }
            oMessage.custom = {exfProgress: false, exfError: bError};
            fnStyleProgress(false);
            await oSignals.onResponse(oMessage);
            oSignals.onClose();
            for (const oAdditional of aAdditional) domChat.addMessage(oAdditional);
        };
        oSignals.stopClicked.listener = () => {
            bStopped = true;
            clearInterval(iTimer);
            oAbort.abort();
            oSignals.onClose();
        };
        try {
            // Custom handlers own request transport, including the existing context interceptor.
            const oDetails = await domChat.requestInterceptor({
                body: oBody instanceof FormData ? oBody : {...oConnect.additionalBodyProps, ...oBody},
                headers: {...oConnect.headers}
            });
            const oHeaders = new Headers(oDetails.headers);
            oHeaders.set('Accept', 'text/event-stream');
            const bMultipart = oDetails.body instanceof FormData;
            if (bMultipart) oHeaders.delete('Content-Type');
            else oHeaders.set('Content-Type', 'application/json');
            const oResponse = await fetch(oConnect.url, {
                method: oConnect.method || 'POST',
                credentials: oConnect.credentials || 'same-origin',
                headers: oHeaders,
                body: bMultipart ? oDetails.body : JSON.stringify(oDetails.body),
                signal: oAbort.signal
            });
            oSignals.onOpen();
            bOpened = true;
            if (!oResponse.ok || !oResponse.headers.get('Content-Type')?.includes('text/event-stream')) {
                const oPayload = await oResponse.json();
                await fnFinish(oPayload, !oResponse.ok);
                return;
            }
            if (!oResponse.body) throw new Error('AI chat returned no response stream.');
            iTimer = setInterval(() => {
                fnRenderProgress().catch((oError) => {
                    console.error('Could not render AI chat progress', oError);
                    oAbort.abort();
                });
            }, 1000);
            await readChatEvents(oResponse.body, async (sEvent, oPayload) => {
                if (bStopped || !domChat.isConnected) {
                    oAbort.abort();
                    return;
                }
                if (bTerminal) throw new Error('AI chat sent an event after its terminal result.');
                if (sEvent === 'status') {
                    oStatus = oPayload;
                    fStatusReceivedAt = performance.now();
                    await fnRenderProgress();
                } else if (sEvent === 'temporary') {
                    if (oPayload.kind !== 'tool_batch' || !Array.isArray(oPayload.calls)) {
                        throw new Error('Unsupported AI chat temporary message.');
                    }
                    aCalls = oPayload.calls;
                    await fnRenderProgress();
                } else if (sEvent === 'result' || sEvent === 'error') {
                    await fnFinish(oPayload, sEvent === 'error');
                } else {
                    throw new Error(`Unsupported AI chat event: ${sEvent}`);
                }
            });
            if (!bTerminal && !bStopped) throw new Error('AI chat ended without a result.');
        } catch (oError) {
            if (!bStopped) {
                console.error('AI chat streaming failed', oError);
                if (!bOpened) oSignals.onOpen();
                await fnFinish({error: oLabels.error}, true);
            }
        } finally {
            clearInterval(iTimer);
            oAbort.abort();
        }
    };
}
