<?php

namespace App\Backups;

/**
 * A fresh SSH key pair made with ssh-keygen, without a passphrase.
 *
 * ed25519 is the default. RSA 4096 is there for control panels and older
 * OpenSSH servers that do not accept ed25519 yet.
 */
final class KeyPair
{
    public const TYPES = ['ed25519', 'rsa'];

    public function __construct(
        public readonly string $privateKey,
        public readonly string $publicKey,
    ) {}

    public static function generate(string $comment, string $type = 'ed25519', ?Shell $shell = null): self
    {
        $type = in_array($type, self::TYPES, true) ? $type : 'ed25519';
        $shell ??= new Shell;
        $comment = preg_replace('/[^A-Za-z0-9@._-]/', '-', $comment) ?: 'openmsp';

        $scratch = Scratch::make();
        try {
            $file = $scratch->file('id_'.$type);
            $args = ['ssh-keygen', '-t', $type, '-N', '', '-C', $comment, '-f', $file, '-q'];
            if ($type === 'rsa') {
                array_splice($args, 3, 0, ['-b', '4096']);
            }
            $shell->mustRun($args, 'ssh-keygen', timeout: 60);

            return new self(
                (string) file_get_contents($file),
                trim((string) file_get_contents($file.'.pub')),
            );
        } finally {
            $scratch->remove();
        }
    }

    /** The public half of a stored private key, or null if it cannot be read. */
    public static function publicFrom(string $privateKey, ?Shell $shell = null): ?string
    {
        $shell ??= new Shell;
        $scratch = Scratch::make();
        try {
            $file = $scratch->write('id_key', rtrim($privateKey)."\n", 0600);
            $result = $shell->run(['ssh-keygen', '-y', '-f', $file], timeout: 30);

            return $result->successful() ? trim($result->output()) : null;
        } finally {
            $scratch->remove();
        }
    }
}
