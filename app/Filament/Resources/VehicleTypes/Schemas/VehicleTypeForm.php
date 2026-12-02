<?php

namespace App\Filament\Resources\VehicleTypes\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class VehicleTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('code')
                    ->required(),
                TextInput::make('capacity')
                    ->required()
                    ->numeric()
                    ->default(1),
                TextInput::make('free_distance_km')
                    ->label('Free distance (km)')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->default(0),
                TextInput::make('icon_url')
                    ->url(),
                Select::make('servedVehicleTypes')
                    ->label('Also receives requests for')
                    ->helperText('Riders with this vehicle type also get trip requests and orders booked for these types, at that type\'s fare. E.g. set Car on Car XL so Car XL riders also get Car requests.')
                    ->relationship(
                        'servedVehicleTypes',
                        'name',
                        fn (Builder $query, ?Model $record) => $query->when($record, fn (Builder $query) => $query->whereKeyNot($record->getKey())),
                    )
                    ->multiple()
                    ->preload(),
                Toggle::make('is_active')
                    ->required(),
            ]);
    }
}
