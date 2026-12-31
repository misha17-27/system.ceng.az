<?php

namespace App\Providers;

use App\Models\Approval;
use App\Models\ApprovalOption;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\Contract;
use App\Models\DailyReport;
use App\Models\Drawing;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\MaterialRequestLine;
use App\Models\MoneyOperation;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\SiteVisit;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\ConcurrencyErrorDetector as KnownWords;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // That PostgreSQL has broken off one of two people, Laravel sees only by the English words, and the server may speak another language.
        $this->app->singleton(ConcurrencyErrorDetector::class, fn () => new class extends KnownWords
        {
            public function causedByConcurrencyError(Throwable $e): bool
            {
                return $e instanceof DeadlockException || $e->getCode() === '40P01' || parent::causedByConcurrencyError($e);
            }
        });
        // A list that the database divides does not know where it ends. Behind its end, by an old address or because it has become shorter, it would say that there is nothing yet.
        $this->app->bind(Paginator::class, function ($app, array $with) {
            if ($with['currentPage'] > 1 && $with['items']->isEmpty()) {
                throw new HttpResponseException(redirect()->to(request()->fullUrlWithoutQuery($with['options']['pageName'])));
            }

            return new Paginator($with['items'], $with['perPage'], $with['currentPage'], $with['options']);
        });
    }

    public function boot(): void
    {
        Gate::define('manage-users', fn (User $user) => $user->managesUsers());
        Gate::define('edit-user', fn (User $user, User $other) => $user->canEditUser($other));
        Gate::define('edit-projects', fn (User $user) => $user->editsProjects());
        Gate::define('see-estimates', fn (User $user) => $user->seesEstimates());
        Gate::define('see-sale', fn (User $user) => $user->seesSale());
        Gate::define('see-costs', fn (User $user) => $user->seesCosts());
        Gate::define('import-estimates', fn (User $user) => $user->importsEstimates());
        Gate::define('see-tenders', fn (User $user) => $user->seesTenders());
        Gate::define('check-drawings', fn (User $user) => $user->checksDrawings());
        Gate::define('edit-offers', fn (User $user) => $user->editsOffers());
        Gate::define('see-contracts', fn (User $user) => $user->seesContracts());
        Gate::define('see-changes', fn (User $user) => $user->seesChanges());
        Gate::define('ask-changes', fn (User $user) => $user->asksChanges());
        Gate::define('count-changes', fn (User $user) => $user->countsChanges());
        Gate::define('see-requests', fn (User $user) => $user->seesRequests());
        Gate::define('edit-requests', fn (User $user) => $user->editsRequests());
        Gate::define('see-approvals', fn (User $user) => $user->seesApprovals());
        Gate::define('edit-approvals', fn (User $user) => $user->editsApprovals());
        Gate::define('send-approvals', fn (User $user) => $user->sendsApprovals());
        Gate::define('see-purchases', fn (User $user) => $user->seesPurchases());
        Gate::define('edit-purchases', fn (User $user) => $user->editsPurchases());
        Gate::define('see-order-prices', fn (User $user) => $user->seesOrderPrices());
        Gate::define('see-waybills', fn (User $user) => $user->seesWaybills());
        Gate::define('see-stock', fn (User $user) => $user->seesStock());
        Gate::define('keep-stock', fn (User $user) => $user->keepsStock());
        Gate::define('reserve-stock', fn (User $user) => $user->reservesStock());
        Gate::define('decide-transfers', fn (User $user) => $user->decidesTransfers());
        Gate::define('approve-extras', fn (User $user) => $user->approvesExtras());
        Gate::define('see-reports', fn (User $user) => $user->seesReports());
        Gate::define('write-reports', fn (User $user) => $user->writesReports());
        Gate::define('approve-reports', fn (User $user) => $user->approvesReports());
        Gate::define('see-money', fn (User $user) => $user->seesMoney());
        Gate::define('see-cash', fn (User $user) => $user->seesCash());
        Gate::define('edit-money', fn (User $user) => $user->editsMoney());
        Gate::define('see-workers', fn (User $user) => $user->seesWorkers());
        Gate::define('see-wages', fn (User $user) => $user->seesWages());
        Gate::define('mark-workers', fn (User $user) => $user->marksWorkers());
        Gate::define('edit-deals', fn (User $user) => $user->editsDeals());
        Gate::define('edit-terms', fn (User $user) => $user->editsTerms());
        Gate::define('edit-wages', fn (User $user) => $user->editsPrices());
        Gate::define('see-statements', fn (User $user) => $user->seesStatements());
        Gate::define('see-settlements', fn (User $user) => $user->seesSettlements());
        Gate::define('see-summary', fn (User $user) => $user->seesSummary());
        Gate::define('see-notices', fn (User $user) => $user->seesNotices());
        Gate::define('see-tasks', fn (User $user) => $user->seesTasks());
        Gate::define('edit-tasks', fn (User $user) => $user->editsTasks());
        Gate::define('see-preparations', fn (User $user) => $user->seesPreparations());
        Gate::define('edit-preparations', fn (User $user) => $user->editsPreparations());
        Gate::define('see-schedule', fn (User $user) => $user->seesSchedule());
        Gate::define('edit-schedule', fn (User $user) => $user->editsSchedule());
        Gate::define('search', fn (User $user) => $user->searches());
        Gate::define('use-assistant', fn (User $user) => $user->usesAssistant());
        Gate::define('see-cabinet', fn (User $user) => $user->seesCabinet());
        Gate::define('edit-cabinet', fn (User $user) => $user->editsCabinet());
        Gate::define('direct', fn (User $user) => $user->isDirector());

        Relation::morphMap(['receipt' => Receipt::class, 'request_line' => MaterialRequestLine::class, 'report' => DailyReport::class, 'invoice' => Invoice::class, 'expense' => Expense::class, 'payment' => MoneyOperation::class, 'project' => Project::class, 'tender' => Tender::class, 'contract' => Contract::class, 'drawing' => Drawing::class, 'visit' => SiteVisit::class, 'preparation' => Preparation::class, 'approval' => Approval::class, 'approval_option' => ApprovalOption::class, 'change' => Change::class, 'change_answer' => ChangeAnswer::class, 'user' => User::class]);
        // With a page number out of all bounds the query itself fails.
        Paginator::currentPageResolver(fn (string $name = 'page') => min(max((int) $this->app['request']->query($name), 1), 100000));
        Password::defaults(fn () => Password::min(8)->letters()->numbers());
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
    }
}
