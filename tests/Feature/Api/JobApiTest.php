<?php

namespace Tests\Feature\Api;

use App\Models\JobListing;
use App\Services\Jobs\JobFingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JobApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesApiDevice;

    public function test_the_board_lists_approved_jobs_with_filters_and_counts(): void
    {
        $this->listing(['title' => 'Junior Web Developer', 'is_remote' => true]);
        $this->listing(['title' => 'IT Officer I', 'employer' => 'City Government', 'sector' => 'government']);
        $this->listing(['title' => 'Secret Pending Job', 'status' => 'pending']);

        $headers = $this->phoneHeaders();

        $this->getJson('/api/v1/jobs', $headers)
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.types.0', 'full-time')
            ->assertJsonPath('data.sectors', ['government', 'private'])
            ->assertJsonPath('data.insights.open', 2)
            ->assertJsonPath('data.insights.government', 1)
            ->assertJsonPath('data.insights.remote', 1);

        $this->getJson('/api/v1/jobs?q=web+developer', $headers)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.title', 'Junior Web Developer');

        $this->getJson('/api/v1/jobs?sector=government', $headers)
            ->assertJsonPath('data.items.0.title', 'IT Officer I');

        $this->getJson('/api/v1/jobs?remote=1', $headers)
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.is_remote', true);
    }

    public function test_a_listing_page_carries_its_sources_and_similar_jobs(): void
    {
        $listing = $this->listing(['title' => 'Junior Web Developer']);
        $listing->sources()->create(['url' => $listing->apply_url, 'label' => 'example.test', 'first_seen_at' => now()]);
        $this->listing(['title' => 'Senior Web Developer']);

        $this->getJson("/api/v1/jobs/{$listing->id}", $this->phoneHeaders())
            ->assertOk()
            ->assertJsonPath('data.listing.title', 'Junior Web Developer')
            ->assertJsonPath('data.listing.source_count', 1)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.sources.0.label', 'example.test')
            ->assertJsonPath('data.similar.0.title', 'Senior Web Developer');
    }

    public function test_a_pending_listing_is_not_public(): void
    {
        $pending = $this->listing(['status' => 'pending']);

        $this->getJson("/api/v1/jobs/{$pending->id}", $this->phoneHeaders())->assertNotFound();
    }

    /** @param array<string, mixed> $attributes */
    private function listing(array $attributes = []): JobListing
    {
        $title = $attributes['title'] ?? 'Programmer';
        $employer = $attributes['employer'] ?? 'Acme';

        return JobListing::create([
            'title' => $title,
            'employer' => $employer,
            'location' => 'Baguio City',
            'employment_type' => 'full-time',
            'sector' => 'private',
            'apply_url' => 'https://example.test/apply/'.uniqid(),
            'description' => 'Do the work.',
            'status' => 'approved',
            'discovered_at' => now(),
            'fingerprint' => JobFingerprint::for($title, $employer),
            ...$attributes,
        ]);
    }
}
