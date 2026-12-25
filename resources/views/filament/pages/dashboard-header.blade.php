@include('filament.pages.date-range-header', [
    'page' => $this,
    'dateRangeForm' => $this->form,
    'actionsBeforeForm' => true,
    'twoRowMobileHeader' => true,
    'headerClass' => 'gymie-dashboard-date-range-header',
])
