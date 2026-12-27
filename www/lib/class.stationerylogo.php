<?php

final class StationeryLogo
{
    public static function svgPdf($data, $directory)
    {
        $path = rtrim($directory, '/\\') . '/stationery-vector-' . hash('sha256', $data) . '.pdf';
        if (is_file($path)) {
            return $path;
        }
        $xml = new DOMDocument();
        if (stripos($data, '<!DOCTYPE') !== false || !$xml->loadXML($data, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $xml->doctype || $xml->documentElement->localName !== 'svg'
            || $xml->documentElement->namespaceURI !== 'http://www.w3.org/2000/svg') {
            throw new RuntimeException('Das SVG-Logo ist ungueltig.');
        }

        // Stdin gives librsvg no base URI for external files.
        $input = tmpfile();
        $temporary = tempnam($directory, 'svg-');
        try {
            if (!$input || !$temporary || fwrite($input, $data) !== strlen($data)) {
                throw new RuntimeException('Das SVG-Logo konnte nicht vorbereitet werden.');
            }
            if (!function_exists('proc_open')) {
                throw new RuntimeException('SVG-Konvertierung auf diesem Server nicht verfuegbar (proc_open).');
            }
            // Older librsvg versions only offer the plain PDF format.
            $converted = false;
            foreach (['pdf1.4', 'pdf'] as $format) {
                rewind($input);
                $process = proc_open(['timeout', '15s', 'rsvg-convert', '--format', $format, '--width', '640', '--keep-aspect-ratio'],
                    [0 => $input, 1 => ['file', $temporary, 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
                if (is_resource($process) && proc_close($process) === 0) {
                    $converted = true;
                    break;
                }
            }
            if (!$converted || !filesize($temporary) || !rename($temporary, $path)) {
                throw new RuntimeException('Das SVG konnte nicht als Vektor-PDF verarbeitet werden.');
            }
            return $path;
        } finally {
            if ($input) fclose($input);
            if ($temporary && is_file($temporary)) unlink($temporary);
        }
    }

    public static function decodeRaster($data, $info)
    {
        if ($info[0] * $info[1] > 16000000) {
            throw new RuntimeException('Das Logo darf maximal 16 Megapixel haben.');
        }
        if ($info['mime'] === 'image/avif' && !function_exists('imagecreatefromavif')) {
            if (!function_exists('proc_open')) throw new RuntimeException('AVIF-Konvertierung auf diesem Server nicht verfuegbar.');
            $input = tmpfile();
            $output = tmpfile();
            try {
                fwrite($input, $data);
                fflush($input);
                $png = stream_get_meta_data($output)['uri'];
                $process = proc_open(['timeout', '15s', 'avifdec', '--png-compress', '1',
                    stream_get_meta_data($input)['uri'], $png . '.png'],
                    [0 => ['file','/dev/null','r'], 1 => ['file','/dev/null','w'], 2 => ['file','/dev/null','w']], $pipes);
                $image = is_resource($process) && proc_close($process) === 0 ? @imagecreatefrompng($png . '.png') : false;
            } finally {
                if (isset($png) && is_file($png . '.png')) unlink($png . '.png');
                fclose($input);
                fclose($output);
            }
        } else {
            $image = @imagecreatefromstring($data);
        }
        if (!$image) throw new RuntimeException('Das Logo konnte nicht gelesen werden.');
        return $image;
    }
}
