<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Exceptions\SourceFetchFailedException;
use App\Models\ContentItem;
use App\Models\Organization;
use App\Models\Project;
use App\Models\Source;
use App\Models\User;
use App\Support\Mapping\ContentItemSourceData;
use App\Support\Mapping\DefaultMappings;
use App\Support\Mapping\MappingEngine;
use App\Support\Mapping\ProviderSchemas;
use App\Support\Mapping\Schemas\YouTubeSourceSchema;
use App\Support\SourceDefinition;
use App\Support\SourceProviderRegistry;
use App\Support\YouTubeChannelReference;
use App\Support\YouTubeSourceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class YouTubeSourceProviderTest extends TestCase
{
    use RefreshDatabase;

    private const CHANNEL_ID = 'UCFctpiB_Hnlk3ejWfHqSm6Q';

    private const PLAYLIST_ID = 'UUFctpiB_Hnlk3ejWfHqSm6Q';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_the_youtube_provider_is_registered_for_forms_and_resolution(): void
    {
        $registry = $this->app->make(SourceProviderRegistry::class);

        $this->assertTrue($registry->has('youtube'));
        $this->assertInstanceOf(YouTubeSourceProvider::class, $registry->get('youtube'));
        $this->assertSame('YouTube channel', $registry->options()['youtube']);
        $this->assertTrue($registry->capabilities('youtube')->supportsConnectionTest);
        $this->assertSame(['channel'], array_map(
            static fn ($field) => $field->name,
            $registry->configurationFields('youtube'),
        ));
    }

    /**
     * @return array<string, array{0: string, 1: string|null, 2: string|null}>
     */
    public static function references(): array
    {
        return [
            'channel id' => [self::CHANNEL_ID, 'channel', self::CHANNEL_ID],
            'channel url' => ['https://www.youtube.com/channel/'.self::CHANNEL_ID.'/videos', 'channel', self::CHANNEL_ID],
            'channel url without scheme' => ['youtube.com/channel/'.self::CHANNEL_ID, 'channel', self::CHANNEL_ID],
            'handle' => ['@Pokemon', 'handle', '@Pokemon'],
            'handle url' => ['https://m.youtube.com/@Pokemon/shorts', 'handle', '@Pokemon'],
            'playlist url' => ['https://www.youtube.com/playlist?list='.self::PLAYLIST_ID, 'playlist', self::PLAYLIST_ID],
            'watch url in a playlist' => ['https://www.youtube.com/watch?v=YJ-sEvE1wj8&list=PL1234567890abcdef', 'playlist', 'PL1234567890abcdef'],
            'playlist id' => ['PL1234567890abcdef', 'playlist', 'PL1234567890abcdef'],
            'legacy user url' => ['https://www.youtube.com/user/pokemon', 'page', 'user/pokemon'],
            'legacy custom url' => ['https://www.youtube.com/c/pokemon', 'page', 'c/pokemon'],
            'another host' => ['https://example.com/@Pokemon', null, null],
            'a single video' => ['https://www.youtube.com/watch?v=YJ-sEvE1wj8', null, null],
            'a short channel id' => ['UCshort', null, null],
            'a bare name' => ['pokemon', null, null],
            'javascript' => ['javascript:alert(1)', null, null],
        ];
    }

    #[DataProvider('references')]
    public function test_channel_references_are_read_from_ids_handles_and_urls(string $input, ?string $kind, ?string $value): void
    {
        $reference = YouTubeChannelReference::parse($input);

        $this->assertSame($kind, $reference?->kind);
        $this->assertSame($value, $reference?->value);
    }

    public function test_an_unreadable_channel_fails_validation_with_a_clear_message(): void
    {
        $rules = $this->app->make(SourceProviderRegistry::class)->configurationRules('youtube');

        $validator = Validator::make(['channel' => 'https://example.com/@Pokemon'], $rules);

        $this->assertTrue($validator->fails());
        $this->assertStringContainsString('@handle', $validator->errors()->first('channel'));
        $this->assertFalse(Validator::make(['channel' => '@Pokemon'], $rules)->fails());
    }

    public function test_a_channel_feed_produces_one_item_per_video(): void
    {
        $this->fakeYouTube();

        $items = $this->provider()->fetch($this->definition(['channel' => self::CHANNEL_ID]));

        $this->assertCount(3, $items);

        $short = $items[0];
        $this->assertSame('YJ-sEvE1wj8', $short->external_id);
        $this->assertSame('https://www.youtube.com/shorts/YJ-sEvE1wj8', $short->canonical_url);
        $this->assertSame('Gholdengo could make fetch happen', $short->title);
        $this->assertSame('#Pokémon #PokemonHorizonsTheSeries #Gholdengo', $short->body);
        $this->assertSame('The Official Pokémon YouTube channel', $short->author);
        $this->assertSame('2026-12-03T19:00:35+00:00', $short->published_at?->toIso8601String());
        $this->assertSame('https://i2.ytimg.com/vi/YJ-sEvE1wj8/hqdefault.jpg', $short->media[0]['url'] ?? null);
        $this->assertSame('image', $short->media[0]['type'] ?? null);

        $video = $items[1];
        $this->assertSame('n8BFwn3NiPY', $video->external_id);
        $this->assertSame('https://www.youtube.com/watch?v=n8BFwn3NiPY', $video->canonical_url);
        $this->assertStringContainsString('Dazzling Decorations', (string) $video->body);
        $this->assertSame('youtube', $video->metadata['provider']);

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://www.youtube.com/feeds/videos.xml?channel_id='.self::CHANNEL_ID));
    }

    public function test_a_playlist_reads_the_playlist_feed_and_keeps_the_same_video_ids(): void
    {
        $this->fakeYouTube();

        $fromPlaylist = $this->provider()->fetch($this->definition([
            'channel' => 'https://www.youtube.com/playlist?list='.self::PLAYLIST_ID,
        ]));
        $fromChannel = $this->provider()->fetch($this->definition(['channel' => self::CHANNEL_ID]));

        $this->assertSame(['YJ-sEvE1wj8', 'n8BFwn3NiPY'], array_map(static fn (ContentItem $item) => $item->external_id, $fromPlaylist));
        $this->assertSame(
            array_map(static fn (ContentItem $item) => $item->external_id, $fromPlaylist),
            array_slice(array_map(static fn (ContentItem $item) => $item->external_id, $fromChannel), 0, 2),
        );

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'playlist_id='.self::PLAYLIST_ID));
    }

    public function test_a_handle_is_resolved_to_its_channel_id_once_at_save_time(): void
    {
        $this->fakeYouTube();

        $config = $this->provider()->resolveConfiguration(['channel' => ' @Pokemon ']);

        $this->assertSame([
            'channel' => '@Pokemon',
            'channel_id' => self::CHANNEL_ID,
            'resolved_from' => '@Pokemon',
        ], $config);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.youtube.com/@Pokemon'
            && $request->hasHeader('Cookie', 'SOCS=CAI'));

        // Fetching a saved source reads only the feed.
        $this->provider()->fetch($this->definition($config));

        Http::assertSentCount(2);
    }

    public function test_an_unchanged_handle_keeps_its_saved_channel_id_without_a_request(): void
    {
        $this->fakeYouTube();

        $previous = ['channel' => '@Pokemon', 'channel_id' => self::CHANNEL_ID, 'resolved_from' => '@Pokemon'];

        $this->assertSame($previous, $this->provider()->resolveConfiguration(['channel' => '@Pokemon'], $previous));

        Http::assertNothingSent();
    }

    public function test_an_edited_channel_does_not_reuse_the_old_channel_id(): void
    {
        $this->fakeYouTube();

        // A connection test merges the edited field over the stored config.
        $this->provider()->fetch($this->definition([
            'channel' => 'https://www.youtube.com/playlist?list='.self::PLAYLIST_ID,
            'channel_id' => 'UCDVwQzmC-FtQCdX3ST9A0Bw',
            'resolved_from' => '@PokemonTCGPocket',
        ]));

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'playlist_id='.self::PLAYLIST_ID));
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'UCDVwQzmC'));
    }

    public function test_an_unsaved_handle_is_looked_up_for_a_preview(): void
    {
        $this->fakeYouTube();

        $items = $this->provider()->fetch($this->definition(['channel' => 'https://www.youtube.com/@Pokemon']));

        $this->assertCount(3, $items);
        Http::assertSentCount(2);
    }

    public function test_an_unknown_handle_is_reported_clearly(): void
    {
        Http::fake(['www.youtube.com/@*' => Http::response('Not found', 404)]);

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage('YouTube has no channel called @nobodyhere. Check the spelling.');

        $this->provider()->resolveConfiguration(['channel' => '@nobodyhere']);
    }

    public function test_a_page_without_a_channel_id_asks_for_the_channel_url(): void
    {
        Http::fake(['www.youtube.com/user/*' => Http::response('<html><head><title>YouTube</title></head></html>', 200)]);

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage('Could not find the channel ID on the YouTube page for youtube.com/user/pokemon.');

        $this->provider()->resolveConfiguration(['channel' => 'https://www.youtube.com/user/pokemon']);
    }

    public function test_a_consent_redirect_is_explained(): void
    {
        Http::fake(['www.youtube.com/@*' => Http::response('', 302, ['Location' => 'https://consent.youtube.com/m?continue=x'])]);

        $this->expectException(SourceFetchFailedException::class);
        $this->expectExceptionMessage('YouTube showed a cookie notice instead of the page for @Pokemon.');

        $this->provider()->resolveConfiguration(['channel' => '@Pokemon']);
    }

    public function test_unknown_channel_and_playlist_ids_are_reported_clearly(): void
    {
        Http::fake(['www.youtube.com/feeds/*' => Http::response('', 404)]);

        $channel = $this->provider()->testConnection($this->definition(['channel' => 'UCaaaaaaaaaaaaaaaaaaaaaa']));
        $playlist = $this->provider()->testConnection($this->definition(['channel' => 'PLaaaaaaaaaaaaaaaaaa']));

        $this->assertFalse($channel->successful);
        $this->assertSame('YouTube has no channel with the ID UCaaaaaaaaaaaaaaaaaaaaaa. Check the channel URL.', $channel->message);
        $this->assertFalse($playlist->successful);
        $this->assertSame('YouTube has no public playlist with the ID PLaaaaaaaaaaaaaaaaaa. Check the playlist URL.', $playlist->message);
    }

    public function test_the_connection_test_reports_the_channel_and_video_count(): void
    {
        $this->fakeYouTube();

        $result = $this->provider()->testConnection($this->definition(['channel' => self::CHANNEL_ID]));

        $this->assertTrue($result->successful);
        $this->assertSame('Reached The Official Pokémon YouTube channel on YouTube and found 3 videos.', $result->message);
    }

    public function test_rate_limits_and_broken_feeds_fail_with_a_message(): void
    {
        Http::fake(['www.youtube.com/feeds/*' => Http::sequence()
            ->push('', 429)
            ->push('<html>not a feed</html>', 200)]);

        $limited = $this->provider()->testConnection($this->definition(['channel' => self::CHANNEL_ID]));
        $broken = $this->provider()->testConnection($this->definition(['channel' => self::CHANNEL_ID]));

        $this->assertSame('YouTube rate-limited the request (HTTP 429). Wait a moment and try again.', $limited->message);
        $this->assertFalse($broken->successful);
        $this->assertStringContainsString('YouTube', (string) $broken->message);
    }

    public function test_saving_a_source_with_a_handle_stores_its_channel_id(): void
    {
        $this->fakeYouTube();
        [$user, $organization, $project] = $this->editorProject();

        $this->actingAs($user)
            ->post(route('broadcast-sources.store', [$organization, $project]), [
                'name' => 'Pokémon videos',
                'type' => 'youtube',
                'config' => ['channel' => '@Pokemon'],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame([
            'channel' => '@Pokemon',
            'channel_id' => self::CHANNEL_ID,
            'resolved_from' => '@Pokemon',
        ], $project->sources()->sole()->config);
    }

    public function test_saving_a_source_with_an_unknown_handle_is_refused_on_the_channel_field(): void
    {
        Http::fake(['www.youtube.com/@*' => Http::response('Not found', 404)]);
        [$user, $organization, $project] = $this->editorProject();

        $this->actingAs($user)
            ->post(route('broadcast-sources.store', [$organization, $project]), [
                'name' => 'Nobody',
                'type' => 'youtube',
                'config' => ['channel' => '@nobodyhere'],
            ])
            ->assertSessionHasErrors(['config.channel' => 'YouTube has no channel called @nobodyhere. Check the spelling.']);

        $this->assertSame(0, $project->sources()->count());
    }

    public function test_renaming_a_source_keeps_its_channel_id_without_reaching_youtube(): void
    {
        [$user, $organization, $project] = $this->editorProject();
        $source = Source::factory()->for($project)->create([
            'type' => 'youtube',
            'config' => ['channel' => '@Pokemon', 'channel_id' => self::CHANNEL_ID, 'resolved_from' => '@Pokemon'],
        ]);

        $this->actingAs($user)
            ->patch(route('sources.update', [$organization, $source]), [
                'name' => 'Renamed',
                'config' => ['channel' => '@Pokemon'],
            ])
            ->assertSessionHasNoErrors();

        $source->refresh();
        $this->assertSame('Renamed', $source->name);
        $this->assertSame(self::CHANNEL_ID, $source->config['channel_id']);
        Http::assertNothingSent();
    }

    public function test_mapping_fields_and_default_mappings_cover_every_destination(): void
    {
        $this->fakeYouTube();
        $item = $this->provider()->fetch($this->definition(['channel' => self::CHANNEL_ID]))[1];
        $data = ContentItemSourceData::from($item);

        $this->assertSame('n8BFwn3NiPY', $data['video_id']);
        $this->assertSame('The Official Pokémon YouTube channel', $data['channel']);
        $this->assertSame($item->body, $data['description']);

        $schema = YouTubeSourceSchema::make();
        $this->assertSame(
            ['title', 'description', 'link', 'media', 'published_at', 'channel', 'video_id'],
            array_map(static fn ($field) => $field->name, $schema->fields),
        );
        $this->assertSame(array_keys(YouTubeSourceSchema::sample()), array_map(static fn ($field) => $field->name, $schema->fields));

        $defaults = new DefaultMappings;

        foreach (['telegram', 'discord', 'webhook', 'recording'] as $destination) {
            $this->assertNotNull($defaults->for('youtube', $destination), $destination);
        }

        $result = (new MappingEngine)->evaluate(
            destinationSchema: (new ProviderSchemas)->destinationSchema('telegram'),
            definition: $defaults->for('youtube', 'telegram'),
            sourceData: $data,
            sourceSchema: $schema,
        );

        $this->assertSame(
            "[UK] Pokémon Pokopia Expansion Pass—Part 2: Dazzling Decorations\n\nWatch: https://www.youtube.com/watch?v=n8BFwn3NiPY",
            $result->data['text'],
        );
        $this->assertSame('https://i3.ytimg.com/vi/n8BFwn3NiPY/hqdefault.jpg', $result->data['media'][0]['url'] ?? null);
    }

    private function fakeYouTube(): void
    {
        $fixtures = base_path('tests/Fixtures/youtube');

        Http::fake(function (Request $request) use ($fixtures) {
            $url = $request->url();

            return match (true) {
                str_starts_with($url, 'https://www.youtube.com/feeds/videos.xml?channel_id='.self::CHANNEL_ID) => Http::response(file_get_contents($fixtures.'/channel-feed.xml'), 200, ['Content-Type' => 'application/atom+xml']),
                str_starts_with($url, 'https://www.youtube.com/feeds/videos.xml?playlist_id='.self::PLAYLIST_ID) => Http::response(file_get_contents($fixtures.'/playlist-feed.xml'), 200, ['Content-Type' => 'application/atom+xml']),
                $url === 'https://www.youtube.com/@Pokemon' => Http::response(file_get_contents($fixtures.'/handle-page.html'), 200, ['Content-Type' => 'text/html']),
                default => Http::response('', 404),
            };
        });
    }

    private function provider(): YouTubeSourceProvider
    {
        return new YouTubeSourceProvider;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function definition(array $config): SourceDefinition
    {
        return new SourceDefinition(type: 'youtube', config: $config, projectId: 1, sourceId: 1);
    }

    /**
     * @return array{0: User, 1: Organization, 2: Project}
     */
    private function editorProject(): array
    {
        $user = User::factory()->create();
        $organization = Organization::factory()->withMember($user, Role::Editor)->create();

        return [$user, $organization, Project::factory()->for($organization)->create()];
    }
}
