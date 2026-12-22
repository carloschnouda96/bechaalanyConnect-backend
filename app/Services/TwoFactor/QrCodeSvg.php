<?php

namespace App\Services\TwoFactor;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** An inline SVG QR for an otpauth URI. The storefront shows it as an <img> data URI, so no HTML is injected. */
class QrCodeSvg
{
    public function render(string $uri, int $size = 220): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd()));

        return $writer->writeString($uri);
    }

    public function dataUri(string $uri, int $size = 220): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($this->render($uri, $size));
    }
}
