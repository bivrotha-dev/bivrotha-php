<?php

declare(strict_types=1);

namespace Bivrotha;

/** Incremental server-sent-events parser: feed raw chunks, get ['event', 'id', 'data'] arrays. */
final class Sse
{
    private string $buf = '';
    private string $event = 'message';
    private string $id = '';
    /** @var list<string> */
    private array $data = [];

    /** @return list<array{event:string,id:string,data:string}> */
    public function feed(string $chunk): array
    {
        $this->buf .= $chunk;
        $out = [];
        while (($i = strpos($this->buf, "\n")) !== false) {
            $line = rtrim(substr($this->buf, 0, $i), "\r");
            $this->buf = (string) substr($this->buf, $i + 1);
            if ($line === '') {
                if ($this->data) {
                    $data = implode("\n", $this->data);
                    $out[] = ['event' => $this->event, 'id' => $this->id, 'data' => $data];
                }
                [$this->event, $this->id, $this->data] = ['message', '', []];
            } elseif ($line[0] !== ':') {
                [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
                $v = str_starts_with($v, ' ') ? substr($v, 1) : $v;
                match ($k) {
                    'event' => $this->event = $v,
                    'id' => $this->id = $v,
                    'data' => $this->data[] = $v,
                    default => null,
                };
            }
        }
        return $out;
    }
}
