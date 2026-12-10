<?php

declare(strict_types=1);

namespace App\Exports;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

class EntriesOutsExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithTitle
{
    private Collection $rows;

    public function __construct(Collection $rows)
    {
        $this->rows = $rows;
    }

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return [
            'Tipo',
            'Departamento',
            'Bloque',
            'Propietario',
            'Persona',
            'DNI',
            'Tipo visita',
            'Titular Airbnb',
            'Huéspedes',
            'Reserva Airbnb',
            'Rango Airbnb',
            'Fecha programada',
            'Hora',
            'Llegada',
            'Salida',
            'Estado',
            'Estado Airbnb',
            'Registrado por',
            'Descripción',
        ];
    }

    public function map($row): array
    {
        $departament = $row['departament'] ?? [];
        $airbnb = $row['airbnb'] ?? [];

        return [
            $row['origin_label'] ?? '—',
            $departament['number'] ?? '—',
            $departament['block'] ?? '—',
            $departament['owner_name'] ?? '—',
            $row['fullname'] ?? '—',
            $row['dni'] ?? '—',
            $row['visit_type_label'] ?? '—',
            $airbnb['name_to'] ?? '—',
            $airbnb['quantity'] ?? '—',
            ! empty($airbnb['id']) ? '#'.$airbnb['id'] : '—',
            $airbnb['range_label'] ?? '—',
            $this->formatDate($row['date'] ?? null),
            $row['hour'] ?? '—',
            $this->formatDateTime($row['arrived_date'] ?? null),
            $this->formatDateTime($row['departed_date'] ?? null),
            $row['status_label'] ?? '—',
            $airbnb['status_label'] ?? '—',
            $row['creator']['name'] ?? '—',
            $row['description'] ?? '—',
        ];
    }

    public function title(): string
    {
        return 'Entradas y salidas';
    }

    private function formatDate($value): string
    {
        if (! $value) {
            return '—';
        }

        return Carbon::parse($value)->format('d/m/Y');
    }

    private function formatDateTime($value): string
    {
        if (! $value) {
            return '—';
        }

        return Carbon::parse($value)->format('d/m/Y H:i');
    }
}
