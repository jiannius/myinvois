<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Jiannius\Myinvois\Events\SubmissionFailed;
use Jiannius\Myinvois\Exceptions\MyinvoisUnavailableException;
use Jiannius\Myinvois\Jobs\SubmitDocuments;
use Jiannius\Myinvois\Models\MyinvoisDocument;
use Jiannius\Myinvois\Models\MyinvoisSubmitAttempt;
use Jiannius\Myinvois\Myinvois;
use Jiannius\Myinvois\Tests\Fixtures\CertFixture;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\Fixtures\Order;
use Jiannius\Myinvois\Tests\Fixtures\OrgOrder;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * jiannius/myinvois#27: LHDN allows 300 characters for a line description. A longer one is
 * refused before anything is sent; the wording is never cut.
 */
class DescriptionLimitTest extends TestCase
{
    protected function myinvois() : Myinvois
    {
        return (new Myinvois)
            ->setClientId('id')
            ->setClientSecret('secret')
            ->setPreprod(false)
            ->setPrivateKey(CertFixture::privateKey())
            ->setCertificate(CertFixture::certificate());
    }

    /** A document whose second line has the description. */
    protected function document(string $type, string $description) : array
    {
        $document = $type === 'consolidated'
            ? DocumentFixture::consolidated(['number' => 'INV-0001'])
            : DocumentFixture::invoice();

        $line = $document['line_items'][0];
        $document['line_items'] = [$line, [...$line, 'description' => $description]];

        return $document;
    }

    public static function types() : array
    {
        return ['invoice' => ['invoice'], 'consolidated' => ['consolidated']];
    }

    protected function assertRefused(\Closure $submit) : void
    {
        try {
            $submit();
            $this->fail('Expected the long description to be refused.');
        }
        catch (\InvalidArgumentException $e) {
            $this->assertSame('Line 2 of INV-0001 has a description of 301 characters. MyInvois allows at most 300.', $e->getMessage());
        }
    }

    #[Test]
    #[DataProvider('types')]
    public function submit_refuses_it_before_any_http_call(string $type) : void
    {
        Http::fake();

        $this->assertRefused(fn () => $this->myinvois()->submitDocuments([$this->document($type, str_repeat('審', 301))]));

        Http::assertNothingSent();
        $this->assertSame(0, MyinvoisDocument::count());
    }

    #[Test]
    #[DataProvider('types')]
    public function with_parents_it_is_refused_before_any_http_call_and_leaves_no_lock(string $type) : void
    {
        Http::fake();
        $order = Order::create();
        $submit = fn () => $this->myinvois()->forParents(['INV-0001' => $order])->submitDocuments([$this->document($type, str_repeat('審', 301))]);

        $this->assertRefused($submit);
        // refused for the same reason again, not as "already in flight"
        $this->assertRefused($submit);

        Http::assertNothingSent();
        $this->assertSame(0, MyinvoisSubmitAttempt::count());
    }

    #[Test]
    public function a_pending_attempt_is_not_looked_up_for_a_document_that_cannot_be_sent() : void
    {
        $order = Order::create();
        $calls = [];
        Http::fake(function (Request $request) use (&$calls) {
            $calls[] = $request->url();

            if (str_contains($request->url(), '/connect/token')) return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);

            throw new ConnectionException('timed out');
        });

        try {
            $this->myinvois()->forParents(['INV-0001' => $order])->submitDocuments([$this->document('invoice', 'short')]);
        }
        catch (MyinvoisUnavailableException) {
        }

        $this->travel(15)->minutes();
        $before = count($calls);

        $this->assertRefused(fn () => $this->myinvois()->forParents(['INV-0001' => $order])->submitDocuments([$this->document('invoice', str_repeat('審', 301))]));

        $this->assertCount($before, $calls);
    }

    #[Test]
    #[DataProvider('types')]
    public function queueing_refuses_it_and_dispatches_nothing(string $type) : void
    {
        Http::fake();
        Queue::fake();
        $order = OrgOrder::create();
        $queue = fn () => Myinvois::queueSubmission([$this->document($type, str_repeat('審', 301))], ['INV-0001' => $order]);

        $this->assertRefused($queue);
        $this->assertRefused($queue);

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    #[Test]
    public function a_job_queued_before_the_limit_reports_it_and_sends_nothing() : void
    {
        Event::fake([SubmissionFailed::class]);
        Http::fake();
        Queue::fake();
        $order = OrgOrder::create();

        Myinvois::queueSubmission([$this->document('invoice', 'short')], ['INV-0001' => $order]);
        $queued = Queue::pushed(SubmitDocuments::class)->first();

        $job = new SubmitDocuments(
            [$this->document('invoice', str_repeat('審', 301))],
            $queued->parents,
            $queued->preprod,
            $queued->lockOwner,
        );
        $job->withFakeQueueInteractions();
        $job->handle();

        Event::assertDispatched(SubmissionFailed::class, fn ($e) => $e->reason === SubmissionFailed::ERROR
            && ! $e->ambiguous
            && str_contains($e->errors[0], 'Line 2 of INV-0001'));
        Http::assertNothingSent();
    }

    #[Test]
    #[DataProvider('types')]
    public function the_fake_refuses_it_too(string $type) : void
    {
        $fake = Myinvois::fake();

        $this->assertRefused(fn () => $fake->submitDocuments([$this->document($type, str_repeat('審', 301))]));

        $this->assertSame(0, MyinvoisDocument::count());
    }

    #[Test]
    #[DataProvider('types')]
    public function exactly_300_characters_as_sent_is_accepted_and_not_cut(string $type) : void
    {
        Http::fake([
            '*/connect/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            '*documentsubmissions*' => Http::response(['submissionUid' => 'SUB1', 'acceptedDocuments' => [['uuid' => 'U1', 'invoiceCodeNumber' => 'INV-0001']]], 202),
        ]);
        $description = str_repeat('審', 300);

        // the spaces around it are trimmed off before sending, so they do not count
        $this->myinvois()->withoutPolling()->submitDocuments([$this->document($type, "  $description  ")]);

        $request = Http::recorded(fn ($request) => str_contains($request->url(), 'documentsubmissions'))->first()[0];
        $ubl = json_decode(base64_decode($request['documents'][0]['document']), true);

        $this->assertSame($description, data_get($ubl, 'Invoice.0.InvoiceLine.1.Item.0.Description.0._'));
    }
}
