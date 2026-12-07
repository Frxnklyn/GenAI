<?php
namespace axenox\GenAI\Facades\AiChatFacade;

use exface\Core\Exceptions\RuntimeException;
use axenox\GenAI\Exceptions\AiRequestCancelledError;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Runs synchronous agent code cooperatively, returning each SSE frame before resuming execution.
 *
 * Unlike IteratorStream, reading a frame does not advance into the next blocking operation.
 */
class StreamingResponseBody implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;
    private \Fiber $execution;
    private string $pending = '';
    private int $position = 0;
    private bool $closed = false;

    /**
     * @param callable(self): void $operation Deferred execution, including terminal error handling.
     */
    public function __construct(callable $operation)
    {
        $this->stream = Utils::streamFor('');
        $this->execution = new \Fiber(function () use ($operation) : void {
            $operation($this);
        });
    }

    /**
     * Emits a JSON event and suspends until the HTTP emitter requests the next frame.
     *
     * @param string $event
     * @param array<string, mixed> $data
     * @return void
     */
    public function emit(string $event, array $data) : void
    {
        if ($this->closed) {
            throw new AiRequestCancelledError('AI chat stream was closed.');
        }
        \Fiber::suspend('event: ' . $event . "\ndata: " . json_encode(
            $data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        ) . "\n\n");
    }

    /**
     * Sends a transport-only keep-alive without changing the displayed message.
     *
     * @return void
     */
    public function heartbeat() : void
    {
        if ($this->closed) {
            throw new AiRequestCancelledError('AI chat stream was closed.');
        }
        \Fiber::suspend(": heartbeat\n\n");
    }

    /**
     * Unwinds suspended execution so its listener and pending-request finally blocks run.
     *
     * {@inheritDoc}
     * @see StreamInterface::close()
     */
    public function close() : void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->pending = '';
        try {
            if ($this->execution->isSuspended()) {
                $this->execution->throw(new AiRequestCancelledError('AI chat stream was closed.'));
            }
        } catch (AiRequestCancelledError $error) {
            // Closing is an intentional cancellation, not another response to send.
        } finally {
            $this->stream->close();
        }
    }

    /**
     * There is no detachable resource; detaching cancels execution just like closing.
     *
     * {@inheritDoc}
     * @see StreamInterface::detach()
     */
    public function detach()
    {
        $this->close();
        return null;
    }

    /**
     * @return bool
     */
    public function isClosed() : bool
    {
        return $this->closed;
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::read()
     */
    public function read($length) : string
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot read a closed AI chat stream.');
        }
        if ($length < 0) {
            throw new RuntimeException('Cannot read a negative number of bytes.');
        }
        if ($length === 0) {
            return '';
        }
        // The standard emitter has echoed the previous read by now. Flush before blocking again.
        if ($this->position > 0 && PHP_SAPI !== 'cli') {
            flush();
        }
        if ($this->pending === '' && ! $this->execution->isTerminated()) {
            $frame = $this->execution->isStarted() ? $this->execution->resume() : $this->execution->start();
            $this->pending = $frame ?? '';
        }
        $chunk = substr($this->pending, 0, $length);
        $this->pending = substr($this->pending, strlen($chunk));
        $this->position += strlen($chunk);
        return $chunk;
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::eof()
     */
    public function eof() : bool
    {
        return $this->closed || ($this->pending === '' && $this->execution->isTerminated());
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::getSize()
     */
    public function getSize() : ?int
    {
        return null;
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::tell()
     */
    public function tell() : int
    {
        return $this->position;
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::isSeekable()
     */
    public function isSeekable() : bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::isWritable()
     */
    public function isWritable() : bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::seek()
     */
    public function seek($offset, $whence = SEEK_SET) : void
    {
        throw new RuntimeException('AI chat streams cannot be replayed.');
    }

    /**
     * {@inheritDoc}
     * @see StreamInterface::write()
     */
    public function write($string) : int
    {
        throw new RuntimeException('AI chat streams are read-only.');
    }
}
