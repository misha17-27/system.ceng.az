<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;

/** The sections of the site that one person sees. Pages of one kind share an item of the menu and are told apart by tabs. */
class Menu
{
    /** @return Collection<string, Collection<int, object{name: string, url: string, here: bool}>> pages by section */
    public static function of(User $user): Collection
    {
        // name, route, whether the person sees it, other pages that belong to it
        $sections = [
            'Panel' => [['Panel', 'panel', $user->isDirector()], ['Yekun hesabatlar', 'summary', $user->isDirector()]],
            'Layihələr' => [['Layihələr', 'home', true, 'projects.*', 'sites.*', 'estimates.*', 'requests*', 'stock*', 'receipts*', 'reports*', 'cabinet*', 'contracts*', 'changes*', 'drawings*', 'gaps*', 'check', 'preparations*', 'visits*', 'schedule*', 'approvals*', 'transfers*', 'deals*', 'accruals*', 'attendance*', 'salaries*', 'extras*'], ['Tenderlər', 'tenders', $user->seesTenders(), 'offers*']],
            'Tapşırıqlar' => [['Tapşırıqlar', 'tasks', $user->seesTasks()], ['Nəzarət', 'control', $user->editsTasks(), 'days-off*']],
            'Satınalma' => [['Satınalma', 'purchases', $user->seesPurchases(), 'orders*'], ['Təchizatçılar', 'suppliers', $user->seesPurchases()]],
            'Maliyyə' => [['İnvoyslar', 'invoices', $user->seesMoney()], ['Ödənişlər', 'payments', $user->seesMoney()], ['Əlavə xərclər', 'expenses', $user->seesMoney()], ['Ustalar və podratçılar', 'performers', $user->seesMoney() && $user->seesWorkers()], ['Texnika', 'machines', $user->seesMoney() && $user->seesWorkers()], ['Kassa və bank', 'cash', $user->seesCash()], ['Yekun hesabatlar', 'summary', ! $user->isDirector() && $user->seesSummary()]],
            'İdarəetmə' => [['Sifarişçilər', 'customers', $user->editsProjects()], ['Əməkdaşlar', 'users', $user->managesUsers()], ['Jurnal', 'journal', $user->isDirector()]],
        ];

        return collect($sections)
            ->map(fn (array $pages) => collect($pages)->filter(fn (array $page) => $page[2])->values()
                ->map(fn (array $page) => (object) ['name' => $page[0], 'url' => route($page[1]), 'here' => request()->routeIs("{$page[1]}*", ...array_slice($page, 3))]))
            ->filter->isNotEmpty()
            // One page alone goes under its own name.
            ->mapWithKeys(fn (Collection $pages, string $section) => [$pages->count() === 1 ? $pages[0]->name : $section => $pages]);
    }

    /** @return Collection<int, object{name: string, url: string, here: bool}> of the section that is open; empty if it has only one page */
    public static function tabs(User $user): Collection
    {
        $pages = self::of($user)->first(fn (Collection $pages) => $pages->contains('here', true), collect());

        return $pages->count() > 1 ? $pages : collect();
    }
}
