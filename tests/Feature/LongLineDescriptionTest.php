<?php

namespace Jiannius\Myinvois\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Jiannius\Myinvois\Events\SubmissionAccepted;
use Jiannius\Myinvois\Events\SubmissionFailed;
use Jiannius\Myinvois\Exceptions\MyinvoisPendingAttemptException;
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
use PHPUnit\Framework\Attributes\Test;

/**
 * jiannius/myinvois#24: a consolidated line description is the row's document_number, a
 * string(255). A longer one is stored cut, and submit, recovery and linking agree on it.
 */
class LongLineDescriptionTest extends TestCase
{
    /** @var mixed what the documentsubmissions POST answers */
    protected $post;

    /** @var array<int, array> the documents/recent entries */
    protected array $recent = [];

    protected function setUp() : void
    {
        parent::setUp();

        config(['services.myinvois.preprod' => false]);
        Sleep::fake();
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));

        // SQLite ignores a varchar length: reject like MySQL in strict mode does
        DB::statement("CREATE TRIGGER document_number_length BEFORE INSERT ON myinvois_documents
            WHEN length(NEW.document_number) > 255
            BEGIN SELECT RAISE(ABORT, 'Data too long for column document_number'); END");

        $this->post = fn () => $this->accepted();

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, '/connect/token')) return Http::response(['access_token' => 'tok', 'expires_in' => 3600]);
            if (str_contains($url, 'documents/recent')) return Http::response(['result' => $this->recent, 'metadata' => ['totalPages' => 1]]);
            if ($request->method() === 'POST') return value($this->post, $request);

            return Http::response(['documentSummary' => []]);
        });
    }

    // ---- helpers -------------------------------------------------------

    /** 300 characters of 3 bytes each, so a cut by bytes would show. */
    protected function long(string $tail = '') : string
    {
        return str_repeat('審', 300 - mb_strlen($tail)).$tail;
    }

    protected function cut(string $description) : string
    {
        return mb_substr($description, 0, 255);
    }

    protected function consolidated(string ...$descriptions) : array
    {
        $document = DocumentFixture::consolidated(['number' => 'CON-A']);
        $document['line_items'] = array_map(fn ($description) => [
            'qty' => 1,
            'description' => $description,
            'unit_price' => 100,
            'subtotal' => 100,
            'classifications' => [['code' => '004']],
        ], $descriptions ?: [$this->long()]);

        return $document;
    }

    protected function accepted()
    {
        return Http::response([
            'submissionUid' => 'SUB1',
            'acceptedDocuments' => [['uuid' => 'UIDA', 'invoiceCodeNumber' => 'CON-A']],
        ], 202);
    }

    protected function entry() : array
    {
        return [
            'uuid' => 'UIDA',
            'submissionUID' => 'SUB1',
            'internalId' => 'CON-A',
            'dateTimeIssued' => '2026-01-15T09:30:00Z',
            'dateTimeReceived' => '2026-12-08T10:00:05Z',
            'status' => 'Valid',
        ];
    }

    protected function myinvois() : Myinvois
    {
        return (new Myinvois)
            ->setClientId('id')
            ->setClientSecret('secret')
            ->setPreprod(false)
            ->setPrivateKey(CertFixture::privateKey())
            ->setCertificate(CertFixture::certificate());
    }

    protected function submit(array $parents, array $document) : mixed
    {
        return $this->myinvois()->forParents($parents)->withoutPolling()->submitDocuments([$document]);
    }

    /** A submission that times out on the POST, leaving pending attempts and no rows. */
    protected function timedOut(array $parents, array $document) : void
    {
        $this->post = fn () => throw new ConnectionException('timed out');

        try {
            $this->submit($parents, $document);
            $this->fail('Expected the timeout.');
        }
        catch (MyinvoisUnavailableException) {
        }

        $this->post = fn () => $this->fail('Nothing may be POSTed.');
        // past the lock the timeout kept
        $this->travel(15)->minutes();
    }

    protected function recover(array $parents, array $document) : void
    {
        try {
            $this->submit($parents, $document);
            $this->fail('Expected the earlier submission to be restored.');
        }
        catch (MyinvoisPendingAttemptException $e) {
            $this->assertSame(MyinvoisPendingAttemptException::RECOVERED, $e->getReason());
        }
    }

    /** Row => parent id, in the order written. */
    protected function rows() : array
    {
        return MyinvoisDocument::orderBy('id')->get()->map(fn ($row) => [$row->document_number, $row->parent_id])->all();
    }

    // ---- submit --------------------------------------------------------

    #[Test]
    public function the_record_is_saved_with_the_description_cut_to_255_characters() : void
    {
        $order = Order::create();

        $this->submit(['CON-A' => $order], $this->consolidated());

        $this->assertSame([[$this->cut($this->long()), $order->id]], $this->rows());
        $this->assertSame([$this->cut($this->long())], MyinvoisSubmitAttempt::sole()->row_numbers);
    }

    #[Test]
    public function the_payload_keeps_the_whole_description() : void
    {
        $this->submit(['CON-A' => Order::create()], $this->consolidated());

        $request = Http::recorded(fn ($request) => str_contains($request->url(), 'documentsubmissions'))->first()[0];
        $ubl = json_decode(base64_decode($request['documents'][0]['document']), true);

        $this->assertSame($this->long(), data_get($ubl, 'Invoice.0.InvoiceLine.0.Item.0.Description.0._'));
    }

    #[Test]
    public function without_parents_the_record_is_saved_too() : void
    {
        $this->myinvois()->withoutPolling()->submitDocuments([$this->consolidated()]);

        $this->assertSame($this->cut($this->long()), MyinvoisDocument::sole()->document_number);
    }

    #[Test]
    public function lines_keyed_by_their_whole_description_that_cut_alike_keep_their_own_parent() : void
    {
        $a = Order::create();
        $b = Order::create();
        [$first, $second] = [$this->long('A'), $this->long('B')];

        $this->submit([$first => $a, $second => $b], $this->consolidated($first, $second));

        $this->assertSame([[$this->cut($first), $a->id], [$this->cut($second), $b->id]], $this->rows());
    }

    #[Test]
    public function row_numbers_are_cut() : void
    {
        $this->assertSame([$this->cut($this->long())], Myinvois::rowNumbers($this->consolidated($this->long('A'), $this->long('B'))));
    }

    #[Test]
    public function the_fake_cuts_the_same_way() : void
    {
        $order = Order::create();

        Myinvois::fake()->forParents([$this->long() => $order])->submitDocuments([$this->consolidated()]);

        $this->assertSame([[$this->cut($this->long()), $order->id]], $this->rows());
    }

    #[Test]
    public function a_stringable_or_empty_description_is_stored_as_before() : void
    {
        $document = $this->consolidated('x', 'y');
        $document['line_items'][0]['description'] = str($this->long());
        $document['line_items'][1]['description'] = '';

        $this->myinvois()->withoutPolling()->submitDocuments([$document]);

        $this->assertSame([$this->cut($this->long()), ''], MyinvoisDocument::orderBy('id')->pluck('document_number')->all());
    }

    // ---- queued --------------------------------------------------------

    protected function queued(array $parents, array $document) : void
    {
        Queue::fake();
        Myinvois::queueSubmission([$document], $parents);

        $job = Queue::pushed(SubmitDocuments::class)->first();
        $job->withFakeQueueInteractions();
        $job->handle();
    }

    #[Test]
    public function the_job_announces_the_cut_number_with_its_parent() : void
    {
        Event::fake([SubmissionAccepted::class]);
        $order = OrgOrder::create();

        $this->queued([$this->long() => $order], $this->consolidated());

        Event::assertDispatched(SubmissionAccepted::class, fn ($e) => $e->documentNumbers === [$this->cut($this->long())]
            && $e->parents === [['type' => OrgOrder::class, 'id' => $order->id]]);
    }

    #[Test]
    public function a_rejection_names_the_same_cut_number_with_its_parent() : void
    {
        Event::fake([SubmissionFailed::class]);
        $order = OrgOrder::create();
        $this->post = fn () => Http::response(['submissionUid' => 'SUB1', 'rejectedDocuments' => [['invoiceCodeNumber' => 'CON-A']]], 202);

        $this->queued([$this->long() => $order], $this->consolidated());

        Event::assertDispatched(SubmissionFailed::class, fn ($e) => $e->documentNumbers === [$this->cut($this->long())]
            && $e->parents === [['type' => OrgOrder::class, 'id' => $order->id]]);
    }

    // ---- recovery and linking ------------------------------------------

    #[Test]
    public function recovery_restores_the_record() : void
    {
        $order = Order::create();
        $this->timedOut(['CON-A' => $order], $this->consolidated());
        $this->recent = [$this->entry()];

        $this->recover(['CON-A' => $order], $this->consolidated());

        $this->assertSame([[$this->cut($this->long()), $order->id]], $this->rows());
        $this->assertSame(MyinvoisSubmitAttempt::ADOPTED, MyinvoisSubmitAttempt::sole()->outcome);
    }

    #[Test]
    public function recovery_restores_an_attempt_recorded_with_the_whole_description() : void
    {
        // what a record that failed to save before this fix left behind
        $order = Order::create();
        $this->timedOut(['CON-A' => $order], $this->consolidated());
        MyinvoisSubmitAttempt::sole()->update(['row_numbers' => [$this->long()]]);
        $this->recent = [$this->entry()];

        $this->recover(['CON-A' => $order], $this->consolidated());

        $this->assertSame([[$this->cut($this->long()), $order->id]], $this->rows());
    }

    #[Test]
    public function recovery_links_a_row_already_saved_for_that_e_invoice_instead_of_adding_one() : void
    {
        $order = Order::create();
        $this->timedOut(['CON-A' => $order], $this->consolidated());
        MyinvoisSubmitAttempt::sole()->update(['row_numbers' => [$this->long()]]);

        // unlinked and older than the attempt, so only the uuid finds it
        MyinvoisDocument::create([
            'document_uuid' => 'UIDA',
            'submission_uid' => 'SUB1',
            'document_number' => $this->cut($this->long()),
            'consolidate_number' => 'CON-A',
            'status' => 'valid',
            'is_preprod' => false,
            'created_at' => now()->subDay(),
        ]);
        $this->recent = [$this->entry()];

        $this->recover(['CON-A' => $order], $this->consolidated());

        $this->assertSame([[$this->cut($this->long()), $order->id]], $this->rows());
    }

    #[Test]
    public function unlinked_rows_are_linked_to_their_parents_by_the_cut_number() : void
    {
        $a = Order::create();
        $b = Order::create();
        // they differ in the first character, so their cut numbers differ too
        [$first, $second] = ['A'.mb_substr($this->long(), 1), 'B'.mb_substr($this->long(), 1)];
        $this->timedOut([$first => $a, $second => $b], $this->consolidated($first, $second));

        // attempts recorded with whole descriptions, rows saved unlinked (no forParents)
        foreach (MyinvoisSubmitAttempt::all() as $attempt) {
            $attempt->update(['row_numbers' => [$attempt->parent_id === $a->id ? $first : $second]]);
        }

        foreach ([$second, $first] as $description) {
            MyinvoisDocument::create([
                'document_uuid' => 'UIDA',
                'submission_uid' => 'SUB1',
                'document_number' => $this->cut($description),
                'consolidate_number' => 'CON-A',
                'status' => 'valid',
                'is_preprod' => false,
            ]);
        }

        $this->recover([$first => $a, $second => $b], $this->consolidated($first, $second));

        $this->assertSame([[$this->cut($second), $b->id], [$this->cut($first), $a->id]], $this->rows());
    }

    #[Test]
    public function unlinked_rows_that_cut_alike_are_shared_out_between_their_parents() : void
    {
        $a = Order::create();
        $b = Order::create();
        [$first, $second] = [$this->long('A'), $this->long('B')];
        $this->timedOut([$first => $a, $second => $b], $this->consolidated($first, $second));

        foreach ([$first, $second] as $description) {
            MyinvoisDocument::create([
                'document_uuid' => 'UIDA',
                'submission_uid' => 'SUB1',
                'document_number' => $this->cut($description),
                'consolidate_number' => 'CON-A',
                'status' => 'valid',
                'is_preprod' => false,
            ]);
        }

        $this->recover([$first => $a, $second => $b], $this->consolidated($first, $second));

        $this->assertEqualsCanonicalizing([$a->id, $b->id], MyinvoisDocument::pluck('parent_id')->all());
    }
}
