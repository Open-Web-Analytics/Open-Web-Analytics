<?php

/**
 * A Core\ResponseSender that records what Response::emit() sends, for tests:
 * Response::begin(new RecordingResponseSender()) before the request.
 */
class RecordingResponseSender implements \OWA\Core\ResponseSender
{
    /** @var int|null */
    public $status = null;

    /** @var list<array{0: string, 1: bool}> line, replace */
    public $headers = [];

    /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
    public $cookies = [];

    /** @var list<string> */
    public $logged = [];

    /** @var string|null what outputStartedAt() answers */
    public $startedAt = null;

    public function outputStartedAt()
    {
        return $this->startedAt;
    }

    public function status($code)
    {
        $this->status = $code;
    }

    public function header($line, $replace)
    {
        $this->headers[] = [$line, $replace];
    }

    public function cookie($name, $value, array $options)
    {
        $this->cookies[] = ['name' => $name, 'value' => $value, 'options' => $options];
    }

    public function log($message)
    {
        $this->logged[] = $message;
    }

    /**
     * The header lines sent, as a browser would read them: a line sent with
     * replace drops the earlier lines of its name.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $out = [];

        foreach ($this->headers as [$line, $replace]) {
            if ($replace) {
                $name = strtolower(strstr($line, ':', true));
                $out  = array_values(array_filter($out, static fn ($l) => strtolower(strstr($l, ':', true)) !== $name));
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * The headers sent: lower-cased name => the values of that name, in order.
     *
     * @return array<string, list<string>>
     */
    public function byName(): array
    {
        $out = [];

        foreach ($this->lines() as $line) {
            [$name, $value] = explode(':', $line, 2);
            $out[strtolower($name)][] = trim($value);
        }

        ksort($out);

        return $out;
    }
}
