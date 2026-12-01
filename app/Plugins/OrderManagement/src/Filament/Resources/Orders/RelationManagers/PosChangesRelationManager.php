<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Filament\Resources\Orders\RelationManagers;

use App\Plugins\OrderManagement\src\Models\Order;
use App\Plugins\OrderManagement\src\Models\OrderPosChange;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Returns and cash-order edits the POS sent after accept (ADR 0001, ADR 0002). */
final class PosChangesRelationManager extends RelationManager
{
    protected static string $relationship = 'posChanges';

    protected static ?string $title = 'تغييرات نقطة البيع';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Order
            && $ownerRecord->posChanges()->exists()
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->paginated(false)
            ->columns([
                TextColumn::make('kind')->label('النوع')->badge()
                    ->formatStateUsing(fn (OrderPosChange $record): string => self::kindLabel($record)),
                TextColumn::make('amount')->label('المبلغ')->money('EGP')
                    ->description(fn (OrderPosChange $record): string => $record->kind === OrderPosChange::KIND_RETURN ? 'المبلغ المسترد' : 'الإجمالي الجديد'),
                TextColumn::make('payload')->label('الأصناف')->wrap()
                    ->formatStateUsing(fn (OrderPosChange $record): string => self::linesSummary($record)),
                TextColumn::make('created_at')->label('التاريخ')->dateTime('Y-m-d H:i'),
            ]);
    }

    private static function kindLabel(OrderPosChange $record): string
    {
        if ($record->kind === OrderPosChange::KIND_UPDATE) {
            return 'تعديل من نقطة البيع';
        }

        return ($record->payload['type'] ?? '') === 'full' ? 'مرتجع كامل' : 'مسترد جزئياً';
    }

    private static function linesSummary(OrderPosChange $record): string
    {
        $lines = is_array($record->payload['lines'] ?? null) ? $record->payload['lines'] : [];
        if ($lines === []) {
            return '—';
        }

        return collect($lines)
            ->map(fn (array $line): string => ($line['name'] ?? '').' × '.mb_rtrim(mb_rtrim(number_format((float) ($line['quantity'] ?? 0), 3, '.', ''), '0'), '.'))
            ->implode('، ');
    }
}
