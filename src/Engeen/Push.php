<?php

declare(strict_types=1);

namespace ExhaustWebsocket\Engeen;

/**
 * Aviso para el puente con `engeen.js` (`assets/exhaust-websocket-engeen.js`): un toast, una línea de consola y/o texto
 * en un elemento de la página. Es inmutable; cada método devuelve una copia.
 *
 *   $publisher->publish(Channels::user($who), Push::new()->toast('success', 'Listo')->text('estado', 'Terminado')->toArray());
 *
 * Los textos se mandan **como texto**: el puente los escapa en el navegador. No escape el HTML aquí también (se vería
 * doble) y no mande marcado: el puente, por defecto, no lo interpreta.
 */
final class Push
{
    /** Tipos de toast que acepta engeen.js. */
    public const TOAST_TYPES = ['info', 'success', 'warning', 'error', 'question'];

    /** Tipos de línea de consola que acepta el puente. */
    public const LOG_TYPES = ['debug', 'info', 'warning', 'error'];

    /** Máximo de un texto, en unidades UTF-16 (como cuenta el cliente: pasado ese largo el puente lo descarta). */
    public const MAX_TEXT = 2000;

    /** Máximo de elementos de página (`text`) por aviso; el puente descarta los que pasen de 20. */
    public const MAX_ELEMENTS = 20;

    /**
     * @param array<string, array<string, mixed>> $commands Comandos ya validados.
     */
    private function __construct(private readonly array $commands = [])
    {
    }

    /**
     * @return self Aviso vacío.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * @param string $type Uno de `TOAST_TYPES`.
     * @param string $title Texto del toast (texto plano).
     * @param int $durationMs Milisegundos visible (1.000 a 10.000).
     * @return self
     * @throws \InvalidArgumentException si el tipo, el texto o la duración no son válidos.
     */
    public function toast(string $type, string $title, int $durationMs = 3000): self
    {
        self::assertIn($type, self::TOAST_TYPES, 'toast');
        self::assertText($title);
        if ($durationMs < 1000 || $durationMs > 10000) {
            throw new \InvalidArgumentException('Toast duration must be between 1000 and 10000 ms');
        }
        return $this->with('toast', $type, ['title' => $title, 'duration' => $durationMs]);
    }

    /**
     * @param string $type Uno de `LOG_TYPES`.
     * @param string $text Línea de consola.
     * @param string|null $details Detalle opcional (texto).
     * @return self
     * @throws \InvalidArgumentException si el tipo o un texto no son válidos.
     */
    public function log(string $type, string $text, ?string $details = null): self
    {
        self::assertIn($type, self::LOG_TYPES, 'log');
        self::assertText($text);
        if ($details !== null) {
            self::assertText($details);
        }
        return $this->with('log', $type, ['text' => $text] + ($details === null ? [] : ['details' => $details]));
    }

    /**
     * Pone texto (no HTML) en el elemento con ese id.
     *
     * @param string $elementId Id del elemento de la página.
     * @param string $text Texto plano.
     * @return self
     * @throws \InvalidArgumentException si el id o el texto no son válidos.
     */
    public function text(string $elementId, string $text): self
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_:.-]{0,199}$/', $elementId)) {
            throw new \InvalidArgumentException('Invalid element id');
        }
        self::assertText($text);
        if (!isset($this->commands['html'][$elementId]) && count($this->commands['html'] ?? []) >= self::MAX_ELEMENTS) {
            throw new \InvalidArgumentException('A push can set at most ' . self::MAX_ELEMENTS . ' elements');
        }
        return $this->with('html', $elementId, $text);
    }

    /**
     * @return array{type: 'engeen', commands: array<string, array<string, mixed>>} Contenido para `Publisher::publish`.
     * @throws \LogicException si el aviso está vacío.
     */
    public function toArray(): array
    {
        if ($this->commands === []) {
            throw new \LogicException('An empty push has nothing to show');
        }
        return ['type' => 'engeen', 'commands' => $this->commands];
    }

    /**
     * @param string $command `toast`, `log` o `html`.
     * @param string $key Tipo o id.
     * @param mixed $value Valor.
     * @return self Copia con el comando agregado (el mismo tipo o id se reemplaza).
     */
    private function with(string $command, string $key, mixed $value): self
    {
        $commands = $this->commands;
        $commands[$command][$key] = $value;
        return new self($commands);
    }

    /**
     * @param string $value Valor a comprobar.
     * @param list<string> $allowed Permitidos.
     * @param string $what Nombre para el mensaje.
     * @return void
     * @throws \InvalidArgumentException si no está permitido.
     */
    private static function assertIn(string $value, array $allowed, string $what): void
    {
        if (!in_array($value, $allowed, true)) {
            throw new \InvalidArgumentException("Invalid {$what} type '{$value}'");
        }
    }

    /**
     * @param string $text Texto a comprobar.
     * @return void
     * @throws \InvalidArgumentException si está vacío o es demasiado largo (en unidades UTF-16).
     */
    private static function assertText(string $text): void
    {
        // el cliente corta por unidades UTF-16 (`String.length`), no por caracteres: un emoji cuenta 2
        if ($text === '' || intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) > self::MAX_TEXT) {
            throw new \InvalidArgumentException('A text must have between 1 and ' . self::MAX_TEXT . ' characters');
        }
    }
}
