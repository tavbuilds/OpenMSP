<?php

namespace App\Filament\Resources\BackupSites\Schemas;

use App\Backups\BackupRunner;
use App\Backups\BackupSettings;
use App\Backups\KeyPair;
use App\Backups\SftpTarget;
use App\Backups\Shell;
use App\Backups\SiteConnection;
use App\Enums\BackupDatabaseMethod;
use App\Enums\SftpAuth;
use App\Enums\SiteProtocol;
use App\Models\BackupSite;
use App\Support\Breakpoints;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Throwable;

class BackupSiteForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Website'))
                ->columns(Breakpoints::TWO)
                ->schema([
                    Select::make('company_id')
                        ->label(__('Customer'))
                        ->relationship('company', 'name')
                        ->searchable()
                        ->preload()
                        ->placeholder(__('Internal (no customer)')),
                    TextInput::make('name')
                        ->label(__('Name'))
                        ->required()
                        ->maxLength(120)
                        ->helperText(__('Also the folder name on the Storage Box, fixed after saving.')),
                    TextInput::make('url')
                        ->label(__('Site address'))
                        ->required()
                        ->url()
                        ->placeholder('https://www.example.nl')
                        ->helperText(__('The address that opens the WordPress folder below. The temporary script is called here.')),
                    Toggle::make('enabled')
                        ->label(__('Nightly backup on'))
                        ->default(true),
                    TextInput::make('run_at')
                        ->label(__('Backup time'))
                        ->placeholder(fn () => BackupSettings::defaultRunAt())
                        ->regex('/^([01]\d|2[0-3]):[0-5]\d$/')
                        ->helperText(__('HH:MM. Empty means the default from Backup storage.')),
                    TextInput::make('retention_days')
                        ->label(__('Keep backups for (days)'))
                        ->numeric()
                        ->required()
                        ->default(183)
                        ->minValue(183)
                        ->maxValue(3650)
                        ->helperText(__('At least 183 days (6 months). Older backups are removed automatically.')),
                ]),
            Section::make(__('Hosting login'))
                ->description(__('The hosting login. OpenMSP only downloads over SFTP; it writes to the site for the temporary script and for a restore.'))
                ->columns(Breakpoints::TWO)
                ->schema([
                    Select::make('protocol')
                        ->label(__('Protocol'))
                        ->options(SiteProtocol::class)
                        ->default(SiteProtocol::Sftp->value)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set): void {
                            $protocol = $state instanceof SiteProtocol ? $state : SiteProtocol::tryFrom((string) $state);
                            if ($protocol) {
                                $set('sftp_port', $protocol->defaultPort());
                                $set('sftp_host_key', null);
                                if ($protocol->isFtp()) {
                                    $set('sftp_auth', SftpAuth::Password->value);
                                    $set('db_method', BackupDatabaseMethod::Agent->value);
                                }
                            }
                        })
                        ->helperText(fn (Get $get) => match (self::protocol($get)) {
                            SiteProtocol::Ftp => __('Plain FTP sends the password and all files unencrypted. Use it only when the host offers nothing else.'),
                            SiteProtocol::Ftps => __('For hosts without SFTP. Password and files are encrypted.'),
                            default => null,
                        })
                        ->columnSpanFull(),
                    TextInput::make('sftp_host')
                        ->label(__('Host'))
                        ->required()
                        ->placeholder('ftp.example.nl')
                        ->regex(SftpTarget::HOST_PATTERN)
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (Set $set) => $set('sftp_host_key', null)),
                    TextInput::make('sftp_port')
                        ->label(__('Port'))
                        ->numeric()
                        ->required()
                        ->default(22)
                        ->minValue(1)
                        ->maxValue(65535)
                        ->live(onBlur: true)
                        ->afterStateUpdated(fn (Set $set) => $set('sftp_host_key', null)),
                    TextInput::make('sftp_username')
                        ->label(__('Username'))
                        ->regex(SftpTarget::USERNAME_PATTERN)
                        ->required(),
                    Select::make('sftp_auth')
                        ->label(__('Log in with'))
                        ->visible(fn (Get $get) => self::protocol($get) === SiteProtocol::Sftp)
                        ->options(SftpAuth::class)
                        ->default(SftpAuth::Password->value)
                        ->required()
                        ->live(),
                    TextInput::make('sftp_password')
                        ->label(__('Password'))
                        ->password()
                        ->revealable()
                        ->visible(fn (Get $get) => self::usesPassword($get))
                        ->required(fn (string $operation, Get $get) => $operation === 'create' && self::usesPassword($get))
                        ->dehydrated(fn ($state) => filled($state))
                        ->helperText(fn (string $operation) => $operation === 'edit' ? __('Leave empty to keep the current password. After changing the host, port or username, enter it again.') : null),
                    // A key OpenMSP generated: the private half stays out of
                    // sight, the public half is what goes into the panel.
                    Hidden::make('sftp_private_key')
                        ->visible(fn (Get $get) => self::usesKey($get) && filled($get('sftp_public_key')))
                        ->dehydrated(fn ($state) => filled($state)),
                    Textarea::make('sftp_public_key')
                        ->label(__('Public key'))
                        ->rows(3)
                        ->readOnly()
                        ->visible(fn (Get $get) => self::usesKey($get) && filled($get('sftp_public_key')))
                        ->helperText(__('Paste this in the control panel. DirectAdmin: Account Manager → SSH Keys → Paste key. The account needs SSH access for the SSH method; SFTP works with the key either way.'))
                        ->extraInputAttributes(['style' => 'font-family: monospace; font-size: .8rem'])
                        ->columnSpanFull(),
                    // A key of your own, pasted in.
                    Textarea::make('sftp_private_key')
                        ->label(__('Private key'))
                        ->rows(4)
                        ->visible(fn (Get $get) => self::usesKey($get) && ! filled($get('sftp_public_key')))
                        ->required(fn (string $operation, Get $get) => $operation === 'create' && self::usesKey($get) && ! filled($get('sftp_public_key')))
                        ->dehydrated(fn ($state) => filled($state))
                        ->helperText(fn (string $operation) => $operation === 'edit'
                            ? __('Leave empty to keep the current key. Keys with a passphrase are not supported.')
                            : __('OpenSSH format, without a passphrase. Or let OpenMSP generate a key pair with the button below.'))
                        ->columnSpanFull(),
                    Actions::make([
                        Action::make('generateKey')
                            ->label(fn (Get $get) => filled($get('sftp_public_key')) ? __('New key pair') : __('Generate key pair'))
                            ->icon('heroicon-o-key')
                            ->color('gray')
                            ->modalHeading(__('Generate an SSH key pair for this site?'))
                            ->modalDescription(__('OpenMSP keeps the private key, encrypted. You paste the public key in the control panel. A key generated earlier for this site stops working here; remove it from the panel as well.'))
                            ->schema([
                                Select::make('type')
                                    ->label(__('Key type'))
                                    ->options([
                                        'ed25519' => 'ed25519 ('.__('recommended').')',
                                        'rsa' => 'RSA 4096 ('.__('for older panels').')',
                                    ])
                                    ->default('ed25519')
                                    ->required(),
                            ])
                            ->action(function (array $data, Get $get, Set $set): void {
                                try {
                                    $pair = KeyPair::generate('openmsp-'.(Str::slug((string) $get('name')) ?: 'site'), (string) $data['type']);
                                } catch (Throwable $e) {
                                    Notification::make()->title(__('Could not generate a key'))->body($e->getMessage())->danger()->send();

                                    return;
                                }

                                $set('sftp_private_key', $pair->privateKey);
                                $set('sftp_public_key', $pair->publicKey);
                                Notification::make()
                                    ->title(__('Key pair generated'))
                                    ->body(__('Paste the public key in the control panel, then test the connection and save.'))
                                    ->success()
                                    ->send();
                            }),
                        Action::make('ownKey')
                            ->label(__('Use my own key instead'))
                            ->link()
                            ->visible(fn (Get $get) => filled($get('sftp_public_key')))
                            ->action(function (Set $set): void {
                                $set('sftp_public_key', null);
                                $set('sftp_private_key', null);
                            }),
                    ])
                        ->key('sftpKeyActions')
                        ->visible(fn (Get $get) => self::usesKey($get))
                        ->columnSpanFull(),
                    TextInput::make('wp_path')
                        ->label(__('WordPress folder'))
                        ->default('public_html')
                        ->placeholder('public_html')
                        ->helperText(__('Relative to the SFTP login folder; empty when you land in it. Use the button to find it.')),
                    Toggle::make('ftp_verify_tls')
                        ->label(__('Check the TLS certificate'))
                        ->default(true)
                        ->visible(fn (Get $get) => self::protocol($get) === SiteProtocol::Ftps)
                        ->helperText(__('Turn off only when the host’s certificate is made out to another name, as on many shared servers. Better: connect with the server name from the certificate.')),
                    Placeholder::make('host_key_status')
                        ->visible(fn (Get $get) => self::protocol($get) === SiteProtocol::Sftp)
                        ->label(__('Host key'))
                        ->content(fn (Get $get) => filled($get('sftp_host_key'))
                            ? __('Pinned. A changed server key stops the backup.')
                            : __('Saved on the first connection.')),
                    Hidden::make('sftp_host_key'),
                    Hidden::make('detected'),
                    Actions::make([
                        Action::make('detect')
                            ->label(__('Test connection and find WordPress'))
                            ->icon('heroicon-o-magnifying-glass')
                            ->action(fn (Get $get, Set $set, $livewire) => self::detect($get, $set, $livewire)),
                    ])->columnSpanFull(),
                ]),
            Section::make(__('Database'))
                ->columns(Breakpoints::TWO)
                ->schema([
                    Select::make('db_method')
                        ->label(__('Method'))
                        ->options(BackupDatabaseMethod::class)
                        ->default(BackupDatabaseMethod::Agent->value)
                        ->required()
                        ->rule(fn (Get $get) => function (string $attribute, $value, \Closure $fail) use ($get): void {
                            $method = $value instanceof BackupDatabaseMethod ? $value : BackupDatabaseMethod::tryFrom((string) $value);
                            if ($method === BackupDatabaseMethod::Ssh && self::protocol($get)->isFtp()) {
                                $fail(__('The SSH method needs an SFTP login. With FTP, use the temporary PHP script for the database.'));
                            }
                        })
                        ->helperText(__('The script needs the site to run PHP over HTTPS; SSH needs shell access on the hosting account, with the same login as SFTP.')),
                    Toggle::make('db_prefix_only')
                        ->label(__('Only tables with this site’s prefix'))
                        ->helperText(__('For a database shared with other installations.')),
                    Placeholder::make('detected_info')
                        ->label(__('From wp-config.php'))
                        ->content(function (Get $get): HtmlString|string {
                            $d = $get('detected');
                            if (! is_array($d) || $d === []) {
                                return __('Not read yet. Use “Test connection and find WordPress”.');
                            }

                            return new HtmlString(e(__('Database')).': <code>'.e((string) ($d['db_name'] ?? '?')).'</code> · '
                                .e(__('User')).': <code>'.e((string) ($d['db_user'] ?? '?')).'</code> · '
                                .e(__('Host')).': <code>'.e((string) ($d['db_host'] ?? '?')).'</code> · '
                                .e(__('Prefix')).': <code>'.e((string) ($d['table_prefix'] ?? '?')).'</code>');
                        })
                        ->columnSpanFull(),
                    Fieldset::make(__('Different database login (optional)'))
                        ->columns(Breakpoints::TWO)
                        ->schema([
                            TextInput::make('db_host')->label(__('Host'))->placeholder(__('from wp-config.php')),
                            TextInput::make('db_name')->label(__('Database'))->placeholder(__('from wp-config.php')),
                            TextInput::make('db_username')->label(__('User'))->placeholder(__('from wp-config.php')),
                            TextInput::make('db_password')
                                ->label(__('Password'))
                                ->password()
                                ->revealable()
                                ->dehydrated(fn ($state) => filled($state))
                                ->placeholder(__('from wp-config.php')),
                        ])
                        ->columnSpanFull(),
                ]),
            Section::make(__('Exclusions'))
                ->description(__('One pattern per line, relative to the WordPress folder. * is anything except /, ** is anything, a leading / anchors at the top, a trailing / means the whole folder. Lines starting with # are notes.'))
                ->collapsible()
                ->schema([
                    Textarea::make('exclude_rules')
                        ->label(__('Leave out'))
                        ->rows(12)
                        ->default(implode("\n", BackupSite::DEFAULT_EXCLUDES))
                        ->extraInputAttributes(['style' => 'font-family: monospace']),
                ]),
            Section::make(__('Notes'))
                ->collapsed()
                ->schema([
                    Textarea::make('notes')->label(__('Notes'))->hiddenLabel(),
                ]),
        ]);
    }

    private static function protocol(Get $get): SiteProtocol
    {
        $value = $get('protocol');

        return $value instanceof SiteProtocol ? $value : (SiteProtocol::tryFrom((string) $value) ?? SiteProtocol::Sftp);
    }

    private static function usesKey(Get $get): bool
    {
        return self::protocol($get) === SiteProtocol::Sftp && self::auth($get) === SftpAuth::Key;
    }

    private static function usesPassword(Get $get): bool
    {
        return ! self::usesKey($get);
    }

    private static function auth(Get $get): SftpAuth
    {
        $value = $get('sftp_auth');

        return $value instanceof SftpAuth ? $value : (SftpAuth::tryFrom((string) $value) ?? SftpAuth::Password);
    }

    /**
     * Connect with what is in the form right now (falling back to the
     * stored secrets while editing), pin the host key, find the WordPress
     * folder and read wp-config.php.
     */
    private static function detect(Get $get, Set $set, mixed $livewire): void
    {
        $record = method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;
        $record = $record instanceof BackupSite ? $record : null;
        $target = [
            'protocol' => self::protocol($get),
            'sftp_host' => $get('sftp_host'),
            'sftp_port' => $get('sftp_port') ?: 22,
            'sftp_username' => $get('sftp_username'),
            'url' => $get('url'),
        ];
        // A stored password is never sent to a host it was not entered for.
        $storedPassword = $record?->passwordStillFor($target) ? $record->sftp_password : null;
        $storedDbPassword = $record?->databasePasswordStillFor($target) ? $record->db_password : null;
        $site = new BackupSite;
        $site->forceFill([
            'name' => (string) $get('name'),
            'url' => (string) $get('url'),
            'protocol' => self::protocol($get),
            'ftp_verify_tls' => (bool) ($get('ftp_verify_tls') ?? true),
            'sftp_host' => (string) $get('sftp_host'),
            'sftp_port' => (int) ($get('sftp_port') ?: 22),
            'sftp_username' => (string) $get('sftp_username'),
            'sftp_auth' => self::auth($get),
            'sftp_password' => filled($get('sftp_password')) ? $get('sftp_password') : $storedPassword,
            'sftp_private_key' => filled($get('sftp_private_key')) ? $get('sftp_private_key') : $record?->sftp_private_key,
            'sftp_host_key' => $get('sftp_host_key'),
            'wp_path' => (string) $get('wp_path'),
            'db_method' => $get('db_method') ?: BackupDatabaseMethod::Agent,
            'db_host' => $get('db_host'),
            'db_name' => $get('db_name'),
            'db_username' => $get('db_username'),
            'db_password' => filled($get('db_password')) ? $get('db_password') : $storedDbPassword,
        ]);

        if (! filled($site->sftp_host) || ! filled($site->sftp_username)) {
            Notification::make()->title(__('Fill in host and username first.'))->warning()->send();

            return;
        }

        try {
            $connection = new SiteConnection($site, new Shell);
        } catch (Throwable $e) {
            Notification::make()->title(__('Connection failed'))->body($e->getMessage())->danger()->send();

            return;
        }

        try {
            $connection->open();
            $set('sftp_host_key', $site->sftp_host_key);

            $found = $connection->detectWordPress();
            if ($found === null) {
                Notification::make()
                    ->title(__('SFTP works, but WordPress was not found'))
                    ->body(__('Fill in the WordPress folder by hand.'))
                    ->warning()
                    ->send();

                return;
            }

            $set('wp_path', $found['path']);
            $site->wp_path = $found['path'];
            $config = $connection->readWpConfig();
            unset($config['db_password']);
            $set('detected', $config);

            $body = __('WordPress in :path, database :db.', [
                'path' => $found['path'] === '' ? '/' : $found['path'],
                'db' => $config['db_name'] ?? '?',
            ]);

            // Check the database route too, when there is enough to go on.
            if (filled($site->url)) {
                $channel = BackupRunner::channelFor($connection);
                try {
                    $info = $channel->ping();
                    $body .= ' '.__('Database reachable: :count tables.', ['count' => $info['tables'] ?? '?']);
                } catch (Throwable $e) {
                    Notification::make()
                        ->title(__('Files OK, database not reachable yet'))
                        ->body($body.' '.$e->getMessage())
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                } finally {
                    $channel->close();
                }
            }

            Notification::make()->title(__('Connection works'))->body($body)->success()->send();
        } catch (Throwable $e) {
            Notification::make()->title(__('Connection failed'))->body($e->getMessage())->danger()->persistent()->send();
        } finally {
            $connection->close();
        }
    }
}
