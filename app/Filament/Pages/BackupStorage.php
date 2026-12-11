<?php

namespace App\Filament\Pages;

use App\Backups\BackupSettings;
use App\Backups\Scan\WordfenceFeed;
use App\Backups\SftpTarget;
use App\Backups\Shell;
use App\Backups\StorageBox;
use App\Support\PlatformSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Where the backups go (a Hetzner Storage Box sub-account, or any SFTP
 * server), when they run, and the Wordfence key for the scan.
 */
class BackupStorage extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static \UnitEnum|string|null $navigationGroup = 'Catalog';

    protected static ?int $navigationSort = 43;

    protected static ?string $slug = 'backup-storage';

    protected string $view = 'filament.pages.backup-storage';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return is_string(static::$navigationGroup)
            ? __(static::$navigationGroup)
            : parent::getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return __('Backup storage');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Backup storage');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->canAdminister() ?? false;
    }

    public function mount(): void
    {
        $this->form->fill($this->currentSettings());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Storage Box'))
                    ->description(__('A Hetzner Storage Box sub-account works well: give it its own folder and turn on SSH support. Port 23 is the Storage Box SSH port.'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('host')
                            ->label(__('Host'))
                            ->placeholder('u123456.your-storagebox.de')
                            ->regex(SftpTarget::HOST_PATTERN),
                        TextInput::make('port')
                            ->label(__('Port'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(65535)
                            ->placeholder('23'),
                        TextInput::make('username')
                            ->label(__('Username'))
                            ->placeholder('u123456-sub1')
                            ->regex(SftpTarget::USERNAME_PATTERN),
                        TextInput::make('password')
                            ->label(__('Password'))
                            ->password()
                            ->revealable()
                            ->helperText(fn (Get $get) => $get('has_password')
                                ? __('Set. Leave empty to keep the current password.')
                                : __('Needed once to install the SSH key, or permanently if you do not use a key.')),
                        TextInput::make('prefix')
                            ->label(__('Folder'))
                            ->placeholder(BackupSettings::DEFAULT_PREFIX)
                            ->helperText(__('Every site gets its own subfolder here, named after the site.')),
                        TextInput::make('host_key')
                            ->label(__('Host key fingerprint'))
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder(__('Saved on the first connection test')),
                    ]),
                Section::make(__('SSH key'))
                    ->description(__('With a key OpenMSP no longer needs the password. Generate a key, then install it on the Storage Box with the button above, and you can remove the password.'))
                    ->schema([
                        Textarea::make('public_key')
                            ->label(__('Public key'))
                            ->rows(2)
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder(__('No key yet')),
                    ]),
                Section::make(__('Schedule and scan'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('run_at')
                            ->label(__('Default backup time'))
                            ->placeholder(BackupSettings::DEFAULT_RUN_AT)
                            ->regex('/^([01]\d|2[0-3]):[0-5]\d$/')
                            ->helperText(__('HH:MM in the platform timezone. A site can pick its own time.')),
                        TextInput::make('wordfence_key')
                            ->label(__('Wordfence Intelligence API key'))
                            ->password()
                            ->revealable()
                            ->helperText(fn (Get $get) => $get('has_wordfence_key')
                                ? __('Set. Leave empty to keep the current key.')
                                : __('Free at wordfence.com, Account, Integrations. Used to report plugins, themes and WordPress versions with known vulnerabilities.')),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        foreach ([
            'host' => PlatformSettings::BACKUP_BOX_HOST,
            'username' => PlatformSettings::BACKUP_BOX_USERNAME,
            'prefix' => PlatformSettings::BACKUP_PATH_PREFIX,
            'run_at' => PlatformSettings::BACKUP_DEFAULT_RUN_AT,
            'port' => PlatformSettings::BACKUP_BOX_PORT,
        ] as $field => $key) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($field === 'prefix') {
                $value = trim($value, '/ ');
            }
            PlatformSettings::set($key, $value === '' ? null : $value);
        }

        // A different host means a different host key.
        if (($data['host'] ?? null) !== ($this->data['saved_host'] ?? null)) {
            PlatformSettings::forget(PlatformSettings::BACKUP_BOX_HOST_KEY);
        }

        if (filled($data['password'] ?? null)) {
            PlatformSettings::set(PlatformSettings::BACKUP_BOX_PASSWORD, $data['password']);
        }
        if (filled($data['wordfence_key'] ?? null)) {
            PlatformSettings::set(PlatformSettings::BACKUP_WORDFENCE_API_KEY, trim((string) $data['wordfence_key']));
        }

        $this->form->fill($this->currentSettings());

        Notification::make()->title(__('Backup settings saved'))->success()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label(__('Save'))
                ->action('save'),
            Action::make('test')
                ->label(__('Test connection'))
                ->color('gray')
                ->action(function (): void {
                    try {
                        $result = app(StorageBox::class)->test();
                        Notification::make()
                            ->title(__('Storage Box connection works'))
                            ->body(__(':count site folder(s). Host key: :fingerprint', [
                                'count' => $result['folders'],
                                'fingerprint' => $result['fingerprints'],
                            ]))
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()->title(__('Storage Box connection failed'))->body($e->getMessage())->danger()->send();
                    }
                    $this->form->fill($this->currentSettings());
                }),
            Action::make('generateKey')
                ->label(fn () => BackupSettings::boxPublicKey() ? __('New SSH key') : __('Generate SSH key'))
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(__('OpenMSP makes a new ed25519 key pair. The private key is stored encrypted. A previous key stops being used.'))
                ->action(function (): void {
                    try {
                        app(StorageBox::class)->generateKey();
                        Notification::make()->title(__('SSH key generated'))->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title(__('Could not generate a key'))->body($e->getMessage())->danger()->send();
                    }
                    $this->form->fill($this->currentSettings());
                }),
            Action::make('installKey')
                ->label(__('Install key on Storage Box'))
                ->color('gray')
                ->visible(fn () => BackupSettings::boxPublicKey() !== null)
                ->requiresConfirmation()
                ->modalDescription(__('OpenMSP logs in once with the password and adds the public key to .ssh/authorized_keys on the Storage Box.'))
                ->action(function (): void {
                    try {
                        app(StorageBox::class)->installKey();
                        Notification::make()->title(__('Key installed. Test the connection; then you can remove the password.'))->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title(__('Could not install the key'))->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('recovery')
                ->label(__('Recovery password'))
                ->color('warning')
                ->modalHeading(__('Recovery password'))
                ->modalDescription(__('This password opens every backup repository, also without OpenMSP (restic -r sftp:… snapshots). Store it in your password manager. If OpenMSP and this password are both lost, the backups cannot be read.'))
                ->modalContent(fn () => new HtmlString('<p style="font-family: monospace; font-size: 1.1rem; user-select: all; word-break: break-all;">'.e(BackupSettings::recoveryPassword()).'</p>'))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close'))
                ->action(fn () => null)
                ->mountUsing(fn () => PlatformSettings::set(PlatformSettings::BACKUP_RECOVERY_SHOWN_AT, now()->toIso8601String())),
            Action::make('wordfence')
                ->label(__('Update Wordfence data'))
                ->color('gray')
                ->visible(fn () => BackupSettings::wordfenceApiKey() !== null)
                ->action(function (): void {
                    try {
                        $count = app(WordfenceFeed::class)->update();
                        Notification::make()->title(__('Wordfence data updated'))->body(__(':count components with known vulnerabilities.', ['count' => $count]))->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title(__('Wordfence update failed'))->body($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    /** @return array<string, mixed> */
    private function currentSettings(): array
    {
        $host = BackupSettings::boxHost();
        $fingerprint = '';
        try {
            $fingerprint = BackupSettings::boxHostKey()
                ? (SftpTarget::fingerprints(BackupSettings::boxHostKey(), new Shell) ?: __('Saved'))
                : '';
        } catch (Throwable) {
            $fingerprint = __('Saved');
        }

        return [
            'host' => $host,
            'saved_host' => $host,
            'port' => PlatformSettings::get(PlatformSettings::BACKUP_BOX_PORT),
            'username' => BackupSettings::boxUsername(),
            'password' => '',
            'has_password' => BackupSettings::boxPassword() !== null,
            'prefix' => PlatformSettings::get(PlatformSettings::BACKUP_PATH_PREFIX),
            'host_key' => $fingerprint,
            'public_key' => BackupSettings::boxPublicKey(),
            'run_at' => PlatformSettings::get(PlatformSettings::BACKUP_DEFAULT_RUN_AT),
            'wordfence_key' => '',
            'has_wordfence_key' => BackupSettings::wordfenceApiKey() !== null,
        ];
    }

    /** For the page view. */
    public function wordfenceStatus(): ?string
    {
        $error = PlatformSettings::get(PlatformSettings::BACKUP_WORDFENCE_LAST_ERROR);
        if (filled($error)) {
            return __('Last Wordfence update failed: :error', ['error' => $error]);
        }

        $at = PlatformSettings::get(PlatformSettings::BACKUP_WORDFENCE_UPDATED_AT);

        return filled($at)
            ? __('Wordfence data from :date.', ['date' => Carbon::parse($at)->timezone(config('app.timezone'))->format('Y-m-d H:i')])
            : null;
    }
}
