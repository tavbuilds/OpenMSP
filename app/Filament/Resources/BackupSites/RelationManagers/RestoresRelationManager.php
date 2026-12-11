<?php

namespace App\Filament\Resources\BackupSites\RelationManagers;

use App\Models\BackupRestore;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class RestoresRelationManager extends RelationManager
{
    protected static string $relationship = 'restores';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Restores');
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label(__('Date'))->dateTime('Y-m-d H:i'),
                TextColumn::make('run.created_at')->label(__('Backup from'))->dateTime('Y-m-d H:i'),
                TextColumn::make('scope')->label(__('What'))->badge()->color('gray'),
                TextColumn::make('status')->label(__('Status'))->badge(),
                TextColumn::make('user.name')->label(__('By'))->placeholder('—'),
                TextColumn::make('error')->label(__('Error'))->limit(80)->placeholder('—')->wrap(),
            ])
            ->recordActions([
                Action::make('log')
                    ->label(__('Log'))
                    ->icon('heroicon-o-document-text')
                    ->color('gray')
                    ->modalHeading(__('Restore log'))
                    ->modalContent(fn (BackupRestore $record) => new HtmlString('<pre style="white-space: pre-wrap; font-size: .8rem;">'.e((string) $record->log).'</pre>'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close'))
                    ->action(fn () => null),
            ])
            ->poll(fn () => $this->getOwnerRecord()->restores()->whereIn('status', ['queued', 'running'])->exists() ? '5s' : null);
    }
}
