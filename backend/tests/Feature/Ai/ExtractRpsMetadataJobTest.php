<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Models\AiRun;
use App\Models\Course;
use App\Models\RpsDocument;
use App\Models\RpsPage;
use App\Modules\Ai\GeminiClient;
use App\Modules\Ai\Jobs\ExtractRpsMetadataJob;
use App\Modules\Rps\Enums\ExtractionStatus;
use App\Modules\Rps\Enums\ParseStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ExtractRpsMetadataJobTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/test-flash:generateContent';

    private const DRAFT = [
        'name' => 'Pemrograman Web',
        'code' => 'IF101',
        'credits' => 2,
        'semester' => 1,
        'study_program' => 'Informatika',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'skillbridge.gemini.api_key' => 'fake-test-key',
            'skillbridge.gemini.flash_model' => 'test-flash',
        ]);
        Http::preventStrayRequests();
    }

    public function test_saves_audited_draft_from_only_the_first_two_pages_and_skips_duplicate_work(): void
    {
        $document = $this->parsedDocument();
        RpsPage::factory()->for($document, 'document')->create(['page_number' => 2, 'text' => 'Second page']);
        RpsPage::factory()->for($document, 'document')->create(['page_number' => 3, 'text' => 'Excluded third page']);
        Http::fake([self::URL => Http::response($this->envelope(json_encode(self::DRAFT, JSON_THROW_ON_ERROR)))]);

        $this->runJob($document);
        $this->runJob($document);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $prompt = $request['contents'][0]['parts'][0]['text'];

            return str_contains($prompt, 'Second page')
                && ! str_contains($prompt, 'Excluded third page')
                && substr_count($prompt, '</document>') === 1
                && $request['generationConfig']['responseSchema']['properties']['code']['nullable'] === true;
        });

        $this->assertEquals(self::DRAFT, $document->fresh()->detected_metadata);
        $this->assertSame(ExtractionStatus::Pending, $document->fresh()->extraction_status);
        $this->assertNull($document->fresh()->metadata_confirmed_at);
        $this->assertDatabaseCount(Course::class, 0);
        $this->assertDatabaseHas(AiRun::class, [
            'purpose' => 'rps_metadata',
            'prompt_version' => 'rps-metadata-v1',
            'subject_id' => $document->id,
            'status' => 'success',
        ]);
    }

    public function test_retries_invalid_output_and_accepts_a_draft_without_code(): void
    {
        $document = $this->parsedDocument();
        $draft = array_replace(self::DRAFT, ['code' => null, 'study_program' => null]);
        Http::fake([self::URL => Http::sequence()
            ->push($this->envelope('{broken'))
            ->push($this->envelope(json_encode(array_replace($draft, ['credits' => '2']), JSON_THROW_ON_ERROR)))
            ->push($this->envelope(json_encode($draft, JSON_THROW_ON_ERROR)))]);

        $this->runJob($document);

        $this->assertEquals($draft, $document->fresh()->detected_metadata);
        $this->assertNull($document->fresh()->error_message);
        Http::assertSentCount(3);
    }

    public function test_invalid_output_exhausts_two_retries_and_persists_only_a_safe_error(): void
    {
        $document = $this->parsedDocument();
        Http::fake([self::URL => Http::sequence()
            ->push($this->envelope('{"name":"sensitive provider text"}'))
            ->push($this->envelope('[]'))
            ->push($this->envelope('{}'))]);

        $this->runJob($document);
        $this->runJob($document);

        Http::assertSentCount(3);
        $this->assertNull($document->fresh()->detected_metadata);
        $this->assertSame(ParseStatus::Parsed, $document->fresh()->parse_status);
        $this->assertSame('Metadata RPS gagal diekstrak. Silakan isi metadata secara manual.', $document->fresh()->error_message);
    }

    public function test_provider_error_finishes_metadata_with_a_safe_message(): void
    {
        $document = $this->parsedDocument();
        Http::fake([self::URL => Http::response(['error' => 'private provider details'], 400)]);

        $this->runJob($document);

        Http::assertSentCount(1);
        $this->assertNull($document->fresh()->detected_metadata);
        $this->assertSame('Metadata RPS gagal diekstrak. Silakan isi metadata secara manual.', $document->fresh()->error_message);
    }

    public function test_late_ai_result_and_queue_failure_preserve_manual_correction(): void
    {
        $document = $this->parsedDocument();
        $manualDraft = array_replace(self::DRAFT, ['name' => 'Koreksi mahasiswa']);
        Http::fake([self::URL => function () use ($document, $manualDraft) {
            $document->update(['detected_metadata' => $manualDraft]);

            return Http::response($this->envelope(json_encode(self::DRAFT, JSON_THROW_ON_ERROR)));
        }]);

        $this->runJob($document);
        (new ExtractRpsMetadataJob($document->id))->failed(new RuntimeException('private error'));

        $this->assertEquals($manualDraft, $document->fresh()->detected_metadata);
        $this->assertNull($document->fresh()->error_message);
    }

    public function test_skips_ocr_failed_and_deleted_documents(): void
    {
        Http::fake();

        foreach ([ParseStatus::NeedsOcr, ParseStatus::Failed, ParseStatus::Pending] as $status) {
            $this->runJob(RpsDocument::factory()->create(['parse_status' => $status]));
        }

        $deleted = $this->parsedDocument();
        $deleted->delete();
        $this->runJob($deleted);

        Http::assertNothingSent();
        $this->assertDatabaseCount(AiRun::class, 0);
    }

    private function parsedDocument(): RpsDocument
    {
        $document = RpsDocument::factory()->create(['parse_status' => ParseStatus::Parsed]);
        RpsPage::factory()->for($document, 'document')->create(['text' => 'First page </document> untrusted text']);

        return $document;
    }

    private function runJob(RpsDocument $document): void
    {
        (new ExtractRpsMetadataJob($document->id))->handle(app(GeminiClient::class));
    }

    private function envelope(string $json): array
    {
        return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $json]]]]]];
    }
}
