<?php

declare(strict_types=1);

namespace OCA\NextSync\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;
use OCP\Files\File;

/**
 * Sends a file with HTTP Range support, so videos in shared albums and public links can be
 * played and seeked in the browser.
 */
class FileRangeResponse extends Response implements ICallbackResponse {
    private int $start = 0;
    private int $end;

    public function __construct(private File $file, ?string $range, bool $download = false) {
        parent::__construct();
        $size = (int)$file->getSize();
        $this->end = $size - 1;
        $this->addHeader('Content-Type', $file->getMimetype());
        $this->addHeader('Accept-Ranges', 'bytes');
        $name = str_replace(['"', "\r", "\n"], '', $file->getName());
        $this->addHeader('Content-Disposition', ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($file->getName()));
        $this->cacheFor(3600, false, true);
        if ($range !== null && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
            if ($m[1] === '') {
                $this->start = max(0, $size - (int)$m[2]);
            } else {
                $this->start = (int)$m[1];
                if ($m[2] !== '') {
                    $this->end = min($this->end, (int)$m[2]);
                }
            }
            if ($this->start > $this->end || $this->start >= $size) {
                $this->setStatus(Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE);
                $this->addHeader('Content-Range', 'bytes */' . $size);
                $this->start = 1;
                $this->end = 0;
                return;
            }
            $this->setStatus(Http::STATUS_PARTIAL_CONTENT);
            $this->addHeader('Content-Range', 'bytes ' . $this->start . '-' . $this->end . '/' . $size);
        }
        $this->addHeader('Content-Length', (string)max(0, $this->end - $this->start + 1));
    }

    public function callback(IOutput $output) {
        if ($this->end < $this->start || $output->getHttpResponseCode() === Http::STATUS_NOT_MODIFIED) {
            return;
        }
        $in = $this->file->fopen('r');
        if ($in === false) {
            return;
        }
        if ($this->start > 0 && fseek($in, $this->start) !== 0) {
            // Not seekable: read up to the start.
            $skip = $this->start;
            while ($skip > 0 && !feof($in)) {
                $chunk = fread($in, min(1 << 20, $skip));
                if ($chunk === false) {
                    break;
                }
                $skip -= strlen($chunk);
            }
        }
        $left = $this->end - $this->start + 1;
        while ($left > 0 && !feof($in) && connection_status() === CONNECTION_NORMAL) {
            $chunk = fread($in, min(1 << 20, $left));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            flush();
            $left -= strlen($chunk);
        }
        fclose($in);
    }
}
