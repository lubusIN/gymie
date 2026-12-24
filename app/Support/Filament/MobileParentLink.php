<?php

namespace App\Support\Filament;

use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;

final class MobileParentLink
{
    /**
     * Resolve a single contextual parent link for nested pages on mobile.
     *
     * @return array{url: string, label: string}|null
     */
    public static function resolve(object $page): ?array
    {
        if ($page instanceof ListRecords) {
            return null;
        }

        if ($page instanceof EditRecord) {
            $resource = $page->getResource();
            $record = $page->getRecord();

            if ($resource::hasPage('view') && $resource::canView($record)) {
                return [
                    'url' => $resource::getUrl('view', ['record' => $record]),
                    'label' => __('app.ui.back_to', [
                        'target' => mb_strtolower((string) $resource::getModelLabel()),
                    ]),
                ];
            }

            if ($resource::canViewAny()) {
                return [
                    'url' => $resource::getUrl('index'),
                    'label' => __('app.ui.back_to', [
                        'target' => mb_strtolower((string) $resource::getPluralModelLabel()),
                    ]),
                ];
            }

            return null;
        }

        if ($page instanceof ViewRecord || $page instanceof CreateRecord) {
            $resource = $page->getResource();

            if ($resource::canViewAny()) {
                return [
                    'url' => $resource::getUrl('index'),
                    'label' => __('app.ui.back_to', [
                        'target' => mb_strtolower((string) $resource::getPluralModelLabel()),
                    ]),
                ];
            }

            return null;
        }

        if (! method_exists($page, 'getBreadcrumbs')) {
            return null;
        }

        $breadcrumbs = $page->getBreadcrumbs();

        if (count($breadcrumbs) <= 1) {
            return null;
        }

        array_pop($breadcrumbs);

        foreach (array_reverse($breadcrumbs, true) as $url => $label) {
            if (is_string($url) && filled($url) && $url !== '#' && is_string($label) && filled($label)) {
                return [
                    'url' => $url,
                    'label' => __('app.ui.back_to', [
                        'target' => mb_strtolower($label),
                    ]),
                ];
            }
        }

        return null;
    }
}
