<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\DropboxUploadGateway;
use App\Exceptions\UploadSessionLostException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Spatie\Dropbox\Client;
use Spatie\Dropbox\Exceptions\BadRequest;
use Tests\Feature\TestCase;

/**
 * Dropbox APIの応答を差し替えて、ゲートウェイがAPIの呼び方と失敗の読み替えを正しく行うことを確かめる。
 */
class DropboxUploadGatewayTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    public function test_upload_overwrites_the_existing_file(): void
    {
        $gateway = $this->gateway([new Response(200, [], '{"name":"a.txt"}')]);

        $gateway->upload('/Backup/1/a.txt', 'hello');

        $arguments = json_decode($this->history[0]['request']->getHeaderLine('Dropbox-API-Arg'), true);
        $this->assertSame('overwrite', $arguments['mode']);
        $this->assertSame('/Backup/1/a.txt', $arguments['path']);
        $this->assertStringEndsWith('files/upload', (string) $this->history[0]['request']->getUri());
    }

    public function test_session_calls_carry_the_session_and_offset(): void
    {
        $gateway = $this->gateway([
            new Response(200, [], '{"session_id":"sid-1"}'),
            new Response(200, [], 'null'),
            new Response(200, [], '{"name":"big.bin"}'),
        ]);

        $this->assertSame('sid-1', $gateway->sessionStart('0123456789'));
        $gateway->sessionAppend('sid-1', 10, 'abc');
        $gateway->sessionFinish('sid-1', 13, 'Backup/1/big.bin');

        $append = json_decode($this->history[1]['request']->getHeaderLine('Dropbox-API-Arg'), true);
        $this->assertSame(['session_id' => 'sid-1', 'offset' => 10], $append['cursor']);
        $finish = json_decode($this->history[2]['request']->getHeaderLine('Dropbox-API-Arg'), true);
        $this->assertSame(['session_id' => 'sid-1', 'offset' => 13], $finish['cursor']);
        $this->assertSame('/Backup/1/big.bin', $finish['commit']['path']);
        $this->assertSame('overwrite', $finish['commit']['mode']);
    }

    public function test_incorrect_offset_carries_the_position_dropbox_expects(): void
    {
        $body = '{"error_summary":"lookup_failed/incorrect_offset/..","error":{".tag":"lookup_failed","lookup_failed":{".tag":"incorrect_offset","correct_offset":30}}}';
        $gateway = $this->gateway([new Response(409, [], $body)]);

        try {
            $gateway->sessionAppend('sid-1', 20, 'abc');
            $this->fail('Expected UploadSessionLostException.');
        } catch (UploadSessionLostException $exception) {
            $this->assertSame(30, $exception->correctOffset);
        }
    }

    public function test_expired_session_is_reported_without_a_position(): void
    {
        $body = '{"error_summary":"lookup_failed/not_found/..","error":{".tag":"lookup_failed","lookup_failed":{".tag":"not_found"}}}';
        $gateway = $this->gateway([new Response(409, [], $body)]);

        try {
            $gateway->sessionFinish('sid-1', 20, 'Backup/a');
            $this->fail('Expected UploadSessionLostException.');
        } catch (UploadSessionLostException $exception) {
            $this->assertNull($exception->correctOffset);
        }
    }

    public function test_other_dropbox_errors_are_not_swallowed(): void
    {
        $gateway = $this->gateway([new Response(409, [], '{"error_summary":"too_many_write_operations/..","error":{".tag":"too_many_write_operations"}}')]);

        $this->expectException(BadRequest::class);
        $gateway->sessionAppend('sid-1', 20, 'abc');
    }

    public function test_metadata_returns_size_and_hash_or_null_when_missing(): void
    {
        $gateway = $this->gateway([
            new Response(200, [], '{".tag":"file","size":5,"content_hash":"abc"}'),
            new Response(409, [], '{"error_summary":"path/not_found/..","error":{".tag":"path","path":{".tag":"not_found"}}}'),
            new Response(200, [], '{".tag":"folder"}'),
        ]);

        $this->assertSame(['size' => 5, 'content_hash' => 'abc'], $gateway->metadata('/Backup/a'));
        $this->assertNull($gateway->metadata('/Backup/missing'));
        $this->assertNull($gateway->metadata('/Backup/folder'));
    }

    /**
     * @param  list<Response>  $responses
     */
    private function gateway(array $responses): DropboxUploadGateway
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new DropboxUploadGateway(new Client('token', new GuzzleClient(['handler' => $stack, 'http_errors' => true])));
    }
}
