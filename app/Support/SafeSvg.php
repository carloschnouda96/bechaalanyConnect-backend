<?php

namespace App\Support;

use DOMDocument;
use DOMElement;

/**
 * Decides whether an uploaded SVG is a plain drawing, safe to store on the public disk.
 *
 * An SVG opened from the storage URL runs on the CMS origin, so anything that can run
 * script or reach elsewhere is refused rather than cleaned: <script>, event handlers,
 * HTML embedded through foreignObject or the XHTML namespace, animation elements (they
 * can rewrite an href to javascript:), links and styles that load anything external,
 * and DOCTYPE/entity tricks. Logos exported from design tools pass; editor metadata in
 * other namespaces (Inkscape, Sodipodi, RDF) is inert and allowed.
 */
final class SafeSvg
{
    private const MAX_BYTES = 1024 * 1024;

    private const SVG_NS = 'http://www.w3.org/2000/svg';
    private const XHTML_NS = 'http://www.w3.org/1999/xhtml';

    /** SVG elements that draw or describe; anything else in the SVG namespace is refused. */
    private const ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'metadata', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath',
        'lineargradient', 'radialgradient', 'stop', 'pattern', 'clippath', 'mask', 'marker', 'image',
        'filter', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite', 'feconvolvematrix',
        'fediffuselighting', 'fedisplacementmap', 'fedistantlight', 'fedropshadow', 'feflood',
        'fefunca', 'fefuncb', 'fefuncg', 'fefuncr', 'fegaussianblur', 'feimage', 'femerge',
        'femergenode', 'femorphology', 'feoffset', 'fepointlight', 'fespecularlighting',
        'fespotlight', 'fetile', 'feturbulence',
    ];

    public static function isSafeFile(string $path): bool
    {
        $size = @filesize($path);
        if ($size === false || $size === 0 || $size > self::MAX_BYTES) {
            return false;
        }

        return self::isSafe((string) file_get_contents($path));
    }

    public static function isSafe(string $svg): bool
    {
        // No DTDs at all: they are how entity expansion and external entities get in.
        if (stripos($svg, '<!DOCTYPE') !== false || stripos($svg, '<!ENTITY') !== false) {
            return false;
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: never fetch anything. No LIBXML_NOENT, so entities are never substituted.
        $loaded = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->documentElement;
        if (!$loaded || !$root || strtolower($root->localName) !== 'svg' || $root->namespaceURI !== self::SVG_NS) {
            return false;
        }

        foreach ($doc->childNodes as $node) {
            // An xml-stylesheet processing instruction (or any other) can pull in external CSS.
            if ($node->nodeType === XML_PI_NODE) {
                return false;
            }
        }

        foreach ($doc->getElementsByTagName('*') as $element) {
            if (!self::isSafeElement($element)) {
                return false;
            }
        }

        return true;
    }

    private static function isSafeElement(DOMElement $element): bool
    {
        $ns = $element->namespaceURI;
        $name = strtolower($element->localName);

        if ($ns === self::XHTML_NS) {
            return false;
        }
        if (($ns === self::SVG_NS || $ns === null) && !in_array($name, self::ALLOWED_ELEMENTS, true)) {
            return false;
        }
        if ($name === 'style' && !self::isSafeCss($element->textContent)) {
            return false;
        }

        foreach ($element->attributes as $attribute) {
            $attrName = strtolower($attribute->localName);
            $value = $attribute->value;

            if (str_starts_with($attrName, 'on') || $attrName === 'base') {
                return false;
            }
            if (preg_match('/^\s*(javascript|vbscript|data:text)/i', $value) || stripos($value, 'javascript:') !== false) {
                return false;
            }
            if ($attrName === 'href' && !self::isSafeReference($value)) {
                return false;
            }
            if ($attrName === 'style' && !self::isSafeCss($value)) {
                return false;
            }
            if (preg_match('/url\s*\(/i', $value) && !self::isSafeCss($value)) {
                return false;
            }
        }

        return true;
    }

    /** Only in-document references (#id) and embedded raster images. */
    private static function isSafeReference(string $value): bool
    {
        $value = trim($value);

        return $value === ''
            || str_starts_with($value, '#')
            || (bool) preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]+$#i', $value);
    }

    /** CSS may only point inside the document: no @import, no url() other than url(#id). */
    private static function isSafeCss(string $css): bool
    {
        if (preg_match('/@import|expression\s*\(|javascript:|behavior\s*:|-moz-binding/i', $css)) {
            return false;
        }

        preg_match_all('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/i', $css, $matches);
        foreach ($matches[2] as $target) {
            if (!str_starts_with(trim($target), '#')) {
                return false;
            }
        }

        return true;
    }
}
