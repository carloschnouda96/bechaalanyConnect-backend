<?php

namespace Tests\Feature\Catalog;

use App\Http\Controllers\Cms\MediaController;
use App\Support\ResizedImage;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Small copies of the catalogue pictures, made the first time they are asked for. */
class ResizedImageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function picture(string $path, int $width, int $height, string $type = 'png', bool $clear = false): void
    {
        $image = imagecreatetruecolor($width, $height);
        if ($clear) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        }
        ob_start();
        $type === 'png' ? imagepng($image) : imagejpeg($image);
        Storage::disk('public')->put($path, ob_get_clean());
    }

    public function test_a_copy_is_made_saved_and_sent(): void
    {
        $this->picture('products/a.png', 1000, 500);

        $response = $this->get('/storage/resized/320/products/a.png.webp')->assertOk()->assertHeader('Content-Type', 'image/webp');

        [$width, $height, $type] = getimagesizefromstring($response->getContent());
        $this->assertSame([320, 160, IMAGETYPE_WEBP], [$width, $height, $type]);
        $this->assertStringContainsString('max-age=31536000', $response->headers->get('Cache-Control'));
        $this->assertEmpty($response->headers->getCookies());
        // Exactly where the web server will look next time, and nothing unfinished beside it.
        $this->assertSame(['resized/320/products/a.png.webp'], Storage::disk('public')->allFiles('resized'));
    }

    public function test_a_small_picture_is_never_enlarged(): void
    {
        $this->picture('products/a.jpg', 200, 100, 'jpg');

        $content = $this->get('/storage/resized/640/products/a.jpg.webp')->assertOk()->getContent();

        $this->assertSame(200, getimagesizefromstring($content)[0]);
    }

    public function test_a_clear_background_stays_clear(): void
    {
        $this->picture('logos/a.png', 400, 400, 'png', true);

        $image = imagecreatefromstring($this->get('/storage/resized/96/logos/a.png.webp')->assertOk()->getContent());

        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 10, 10))['alpha']);
    }

    public function test_a_phone_photo_lying_on_its_side_is_turned(): void
    {
        // White with a black mark in the stored top left corner.
        $image = imagecreatetruecolor(800, 400);
        imagefill($image, 0, 0, 0xffffff);
        imagefilledrectangle($image, 0, 0, 199, 99, 0);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();

        // Where the standard says that corner must be shown, for each way a camera can be held.
        $corners = [1 => 'top left', 2 => 'top right', 3 => 'bottom right', 4 => 'bottom left', 5 => 'top left', 6 => 'top right', 7 => 'bottom right', 8 => 'bottom left'];
        foreach ($corners as $orientation => $corner) {
            $exif = "Exif\0\0MM\0\x2a\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr($orientation) . "\0\0\0\0\0\0";
            Storage::disk('public')->put("products/{$orientation}.jpg", "\xff\xd8\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

            $copy = imagecreatefromstring($this->get("/storage/resized/320/products/{$orientation}.jpg.webp")->assertOk()->getContent());

            [$width, $height] = [imagesx($copy), imagesy($copy)];
            $this->assertSame($orientation < 5 ? [320, 160] : [320, 640], [$width, $height], "orientation {$orientation}");
            $x = str_contains($corner, 'left') ? 8 : $width - 9;
            $y = str_contains($corner, 'top') ? 8 : $height - 9;
            $this->assertLessThan(60, imagecolorat($copy, $x, $y) & 0xff, "orientation {$orientation} at the {$corner}");
            $this->assertGreaterThan(200, imagecolorat($copy, $width - 1 - $x, $height - 1 - $y) & 0xff, "orientation {$orientation} opposite");
        }
    }

    public function test_a_picture_that_cannot_be_converted_sends_the_original(): void
    {
        Storage::disk('public')->put('products/broken.png', 'not a picture');

        $this->get('/storage/resized/320/products/broken.png.webp')
            ->assertRedirect(Storage::disk('public')->url('products/broken.png'));
        $this->assertSame([], Storage::disk('public')->allFiles('resized'));
    }

    public function test_the_command_makes_only_the_missing_copies(): void
    {
        $this->picture('products/a.png', 1000, 500);
        $this->picture('receipts/b.png', 1000, 500);
        Storage::disk('public')->put('products/broken.png', 'not a picture');
        Storage::disk('public')->put('resized/480/products/a.png.webp', 'already there');

        $this->artisan('pictures:resize')->expectsOutputToContain('products/broken.png')->assertSuccessful();

        $this->assertSame('already there', Storage::disk('public')->get('resized/480/products/a.png.webp'));
        $this->assertCount(count(ResizedImage::WIDTHS), Storage::disk('public')->allFiles('resized'));

        $this->artisan('pictures:resize')->expectsOutputToContain('0 copies made')->assertSuccessful();
    }

    public function test_the_media_library_hides_the_copies_and_deletes_them_with_the_picture(): void
    {
        $this->picture('products/a.png', 1000, 500);
        $this->picture('products/b.png', 1000, 500);
        $this->get('/storage/resized/320/products/a.png.webp')->assertOk();
        $this->get('/storage/resized/640/products/a.png.webp')->assertOk();
        $this->get('/storage/resized/320/products/b.png.webp')->assertOk();
        $admin = new Admin();
        $admin->forceFill(['name' => 'Test', 'email' => 'media-' . uniqid() . '@example.test', 'password' => 'x', 'admin_role_id' => null])->save();
        $this->actingAs($admin, 'admin');

        $this->picture('banners/c.png', 1000, 500);

        // Only the list is checked, so the page itself is not drawn.
        $request = Request::create('/admin/cms-media', 'GET', ['custom_search' => 'Products', 'sort_by' => 'file_name', 'sort_order' => 'asc']);
        $controller = Route::getRoutes()->match($request)->getControllerClass();
        $this->assertSame(MediaController::class, $controller);
        $list = app($controller)->showMedia($request)->getData()['mediaItems'];
        $this->assertSame(['products/a.png', 'products/b.png'], array_column($list->items(), 'file_path'));

        $this->delete('/admin/cms-media/destroy', ['delete_path' => 'products/a.png'])->assertRedirect();

        $this->assertSame(['banners/c.png', 'products/b.png', 'resized/320/products/b.png.webp'], Storage::disk('public')->allFiles());
    }

    #[DataProvider('refused')]
    public function test_other_addresses_are_refused(string $address): void
    {
        $this->picture('products/a.png', 1000, 500);
        $this->picture('resized/320/b.png', 1000, 500);
        $this->picture('receipts/a.png', 1000, 500);
        Storage::disk('public')->put('files/a.svg', '<svg/>');

        $this->get('/storage/resized/' . $address)->assertNotFound();
        $this->assertSame(['resized/320/b.png'], Storage::disk('public')->allFiles('resized'));
    }

    public static function refused(): array
    {
        return [
            'a width that is not offered' => ['321/products/a.png.webp'],
            'a missing picture' => ['320/products/none.png.webp'],
            'not a picture' => ['320/files/a.svg.webp'],
            'a receipt that was never moved' => ['320/receipts/a.png.webp'],
            'a private folder behind an extra slash' => ['320//receipts/a.png.webp'],
            'a private folder behind a dot' => ['320/./receipts/a.png.webp'],
            'a private folder behind an extra slash further in' => ['320/products//receipts/a.png.webp'],
            'a copy of a copy behind an extra slash' => ['320//resized/320/b.png.webp'],
            'a copy of a copy' => ['320/resized/320/b.png.webp'],
            'outside the folder' => ['320/products/..%2F..%2Fprivate%2Fa.png.webp'],
        ];
    }
}
