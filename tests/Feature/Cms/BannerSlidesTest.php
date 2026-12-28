<?php

namespace Tests\Feature\Cms;

use App\BannerSwiper;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsCmsAdmin;
use Tests\TestCase;

/** The homepage banner slides: what staff may upload, and what the storefront is told. */
class BannerSlidesTest extends TestCase
{
    use ActsAsCmsAdmin;

    private const MP4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08mdat";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        DB::table('banner_swiper')->delete();
    }

    private function form(string $title, array $more = []): array
    {
        return $more + [
            'draft_cms_field' => 0,
            'en' => ['title' => $title, 'subtitle' => '', 'description' => ''],
            'ar' => ['title' => $title, 'subtitle' => '', 'description' => ''],
        ];
    }

    private function add(string $title, array $more = [])
    {
        return $this->actingAs($this->cmsAdmin(), 'admin')->postJson($this->cmsUrl('banner-swiper'), $this->form($title, $more));
    }

    private function save(int $id, array $more = [])
    {
        return $this->actingAs($this->cmsAdmin(), 'admin')->putJson($this->cmsUrl('banner-swiper/' . $id), $this->form('Slide', $more));
    }

    /** A real file: Laravel's fake ones take their type from the name and never from the content. */
    private static function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'banner');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function mp4(): UploadedFile
    {
        return self::upload('clip.mp4', self::MP4);
    }

    private function slides(): array
    {
        return $this->getJson('/api/en/home')->assertOk()->json('bannerSwiper');
    }

    public function test_a_slide_without_files_has_no_addresses(): void
    {
        $this->add('Only text')->assertOk();

        $this->assertSame([['image' => null, 'video' => null]], array_column($this->slides(), 'full_path'));
    }

    public function test_an_image_and_a_video_are_stored_and_sent(): void
    {
        $this->add('Both', ['image' => UploadedFile::fake()->image('a.png', 20, 20), 'video' => $this->mp4()])->assertOk();

        $slide = BannerSwiper::firstOrFail();
        Storage::disk('public')->assertExists([$slide->image, $slide->video]);
        $this->assertStringEndsWith('.mp4', $slide->video);
        $this->assertStringEndsWith($slide->video, $this->slides()[0]['full_path']['video']);
    }

    public function test_a_new_slide_goes_last_so_the_headline_stays(): void
    {
        foreach (['First', 'Second', 'Third'] as $title) {
            $this->add($title)->assertOk();
        }

        $this->assertSame(['First', 'Second', 'Third'], array_column($this->slides(), 'title'));
    }

    public function test_a_slide_without_a_position_comes_after_the_others(): void
    {
        $this->add('First')->assertOk();
        $this->add('Second')->assertOk();
        BannerSwiper::whereTranslation('title', 'First')->update(['ht_pos' => null]);

        $this->assertSame(['Second', 'First'], array_column($this->slides(), 'title'));
    }

    public function test_a_new_slide_goes_after_one_without_a_position(): void
    {
        $this->add('First')->assertOk();
        BannerSwiper::query()->update(['ht_pos' => null]);
        $this->add('Second')->assertOk();

        $this->assertSame(['First', 'Second'], array_column($this->slides(), 'title'));
    }

    #[DataProvider('refusedFiles')]
    public function test_a_wrong_or_oversized_file_is_refused(string $field, \Closure $file): void
    {
        $this->add('Refused', [$field => $file()])->assertStatus(422)->assertJsonValidationErrors($field);

        $this->assertSame(0, BannerSwiper::count());
    }

    public static function refusedFiles(): array
    {
        return [
            'text named mp4' => ['video', fn () => self::upload('clip.mp4', 'just text')],
            'quicktime' => ['video', fn () => self::upload('clip.mov', "\x00\x00\x00\x14ftypqt  \x00\x00\x00\x00qt  ")],
            'image as video' => ['video', fn () => UploadedFile::fake()->image('a.png')],
            'video over 20 MB' => ['video', fn () => UploadedFile::fake()->create('clip.mp4', 20481, 'video/mp4')],
            'image over 5 MB' => ['image', fn () => UploadedFile::fake()->image('a.png')->size(5121)],
            'video as image' => ['image', fn () => self::upload('clip.mp4', self::MP4)],
        ];
    }

    /** PHP drops a file above its own limit and only reports the error. */
    #[DataProvider('fields')]
    public function test_a_file_above_the_php_limit_is_refused_with_a_reason(string $field): void
    {
        $file = new UploadedFile('', 'large.bin', null, UPLOAD_ERR_INI_SIZE, true);

        $this->add('Refused', [$field => $file])->assertStatus(422)->assertJsonValidationErrors($field);
        $this->assertSame(0, BannerSwiper::count());
    }

    public static function fields(): array
    {
        return [['image'], ['video']];
    }

    public function test_saving_keeps_the_files_and_remove_clears_them(): void
    {
        $this->add('Slide', ['image' => UploadedFile::fake()->image('a.png', 20, 20), 'video' => $this->mp4()])->assertOk();
        $slide = BannerSwiper::firstOrFail();

        $this->save($slide->id)->assertOk();
        $this->assertSame([$slide->image, $slide->video], [$slide->fresh()->image, $slide->fresh()->video]);

        $this->save($slide->id, ['remove_file_image' => 1])->assertOk();
        $this->assertNull($slide->fresh()->image);
        $this->assertSame($slide->video, $slide->fresh()->video);

        $this->save($slide->id, ['remove_file_video' => 1])->assertOk();
        $this->assertSame(['image' => null, 'video' => null], $this->slides()[0]['full_path']);
    }

    public function test_the_migration_registers_the_video_once(): void
    {
        $page = fn () => json_decode(DB::table('cms_pages')->where('route', 'banner-swiper')->value('fields'), true);
        $before = $page();

        // The column is already there, so this changes no table.
        (require database_path('migrations/2026_12_28_000004_add_banner_video.php'))->up();

        $this->assertTrue(Schema::hasColumn('banner_swiper', 'video'));
        $this->assertSame(['image', 'video'], array_column($page(), 'name'));
        $this->assertEquals($before, $page());
    }
}
