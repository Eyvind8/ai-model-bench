@props(['leaders'])
@php
    $num = fn (?float $v, int $p = 2) => $v === null ? '-' : (string) round($v, $p);
    $pct = fn (?float $v) => $v === null ? '-' : round($v * 100).'%';
@endphp
<div class="card overflow-x-auto">
    <table class="tbl">
        <thead>
        <tr>
            <th>#</th><th>Модель</th>
            <th title="Прогонів, у яких брала участь">Прогони</th>
            <th title="Успішні відповіді / всього завершених">OK</th>
            <th title="Помилки та ліміти серед завершених">Помилки</th>
            <th title="Відповідь містить JSON-обʼєкт">JSON</th>
            <th title="JSON відповідає схемі сценарію">Схема</th>
            <th title="Медіана затримки">p50, мс</th>
            <th title="Середня похибка оцінки від вашого еталону по всіх прогонах (менше - краще); у дужках - кількість пар">MAE</th>
            <th title="Частка оцінок у межах ±1 від еталону">±1</th>
            <th title="Ваша середня оцінка відповідей 1-5">Ваша</th>
            <th title="Рейтинг за всіма сліпими порівняннями">Elo</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($leaders as $row)
            <tr>
                <td class="muted">{{ $loop->iteration }}</td>
                <td class="mono">{{ $row->model->ref() }}</td>
                <td>{{ $row->runs }}</td>
                <td>{{ $row->ok }}/{{ $row->answers }}</td>
                <td>{{ $pct($row->errorRate) }}</td>
                <td>{{ $pct($row->jsonValidRate) }}</td>
                <td>{{ $pct($row->schemaValidRate) }}</td>
                <td>{{ $num($row->latencyP50, 0) }}</td>
                <td>{{ $num($row->accuracy?->mae) }} @if ($row->accuracy)<span class="muted text-xs">({{ $row->accuracy->count }})</span>@endif</td>
                <td>{{ $pct($row->accuracy?->within1) }}</td>
                <td>{{ $num($row->humanRating, 1) }}</td>
                <td>{{ $row->elo ? round($row->elo->rating) : '-' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
<p class="text-xs muted">Усі завершені відповіді всіх прогонів разом. Порядок: спершу моделі з точністю відносно еталону (менша MAE вище), далі за часткою успішних відповідей. Оцінки судді сюди не входять - різні судді непорівнянні, дивіться їх на сторінці прогону.</p>
