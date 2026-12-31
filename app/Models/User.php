<?php

namespace App\Models;

use App\Support\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\RateLimiter;

class User extends Authenticatable
{
    protected $fillable = ['full_name', 'username', 'phone'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = ['can_view_costs' => false, 'can_use_assistant' => false, 'must_change_password' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'can_view_costs' => 'boolean', 'can_use_assistant' => 'boolean', 'must_change_password' => 'boolean', 'is_active' => 'boolean'];
    }

    public function roles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    public function memberProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class);
    }

    public function assistantKeys(): HasMany
    {
        return $this->hasMany(AssistantKey::class);
    }

    /** Whoever has to sign in anew, or may not any more, has the assistant switched off as well. */
    public function dropAssistantKeys(): int
    {
        return $this->assistantKeys()->working()->update(['revoked_at' => now()]);
    }

    public function hasRole(Role ...$roles): bool
    {
        return $this->roles->pluck('role')->intersect(array_column($roles, 'value'))->isNotEmpty();
    }

    /** Under what the wrong attempts to sign in with this name are counted. */
    public static function attempts(string $username): string
    {
        return 'login:'.sha1($username);
    }

    /** The password is handed over once, and the person has to replace it at the first sign-in. It opens at once: whoever has forgotten the old one has usually tried it too often before. */
    public function giveTemporaryPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $part = fn () => implode('', array_map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)], range(1, 4)));
        $this->must_change_password = true;
        RateLimiter::clear(self::attempts((string) $this->username));

        return $this->password = "{$part()}-{$part()}-{$part()}";
    }

    /** @param array<string> $roles */
    public function setRoles(array $roles): void
    {
        $this->roles()->delete();
        foreach (array_unique($roles) as $role) {
            $this->roles()->create(['role' => Role::from($role)->value]);
        }
        $this->unsetRelation('roles');
    }

    public function roleNames(): string
    {
        return collect(Role::cases())->filter(fn (Role $role) => $this->hasRole($role))->map->label()->implode(', ');
    }

    public function isDirector(): bool
    {
        return $this->hasRole(Role::Director);
    }

    public function managesUsers(): bool
    {
        return $this->hasRole(Role::Director, Role::Admin);
    }

    /** An administrator must not take over an account that sees more than they do. */
    public function canEditUser(User $other): bool
    {
        return $this->isDirector() || ($this->managesUsers() && ! $other->isDirector() && ! $other->can_view_costs);
    }

    public function editsProjects(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager);
    }

    /** Purchase and labour prices, cost and profit. */
    public function seesCosts(): bool
    {
        return $this->isDirector() || ($this->can_view_costs && ! $this->hasRole(Role::Customer));
    }

    public function seesSale(): bool
    {
        return $this->seesCosts() || $this->hasRole(Role::Manager, Role::Estimator, Role::Finance);
    }

    public function seesEstimates(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman, Role::Buyer, Role::Storekeeper, Role::Finance);
    }

    public function importsEstimates(): bool
    {
        return $this->isDirector() || ($this->seesCosts() && $this->hasRole(Role::Estimator, Role::Manager));
    }

    /** Cards that have no contract yet, and the offers made for them. */
    public function seesTenders(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator);
    }

    /** Drawings, what was written down from them, and the differences with the estimate. The cost in them only with seesCosts(). */
    public function checksDrawings(): bool
    {
        return $this->seesTenders();
    }

    /** Prices are prepared by those who load estimates: they work with the cost. */
    public function editsOffers(): bool
    {
        return $this->importsEstimates();
    }

    public function seesContracts(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Finance);
    }

    /** What is asked to be changed in the contract, and what becomes of it. Sale prices and sums only with seesSale(), the cost only with seesCosts(): the foreman sees neither. */
    public function seesChanges(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman, Role::Finance);
    }

    /** Writes down what was asked for. */
    public function asksChanges(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman);
    }

    /** Volumes, sale prices and sums of a change. Unlike importsEstimates() it needs no right to the cost: what a new line costs is asked only with seesCosts(). */
    public function countsChanges(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator);
    }

    public function seesRequests(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman, Role::Buyer, Role::Storekeeper);
    }

    public function editsRequests(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Foreman, Role::Buyer);
    }

    /** What the customer has been asked about materials. What nobody has sent yet is only for those who prepare it: see Approval::scopeVisibleTo(). */
    public function seesApprovals(): bool
    {
        return $this->seesRequests();
    }

    public function editsApprovals(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Buyer);
    }

    /** Says what has to be asked, sends it to the customer, and writes down an answer that was given on paper. */
    public function sendsApprovals(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager);
    }

    /** The price that is agreed with the customer is a price of the sale: whoever only buys would read the profit from it. */
    public function seesAgreedPrices(): bool
    {
        return $this->seesSale() || $this->isOutsider();
    }

    /** Only a person of the customer answers, and only in the projects where the manager has allowed it. To see a project is not enough. */
    public function mayApprove(Project $project): bool
    {
        return $this->mayAnswer($project, 'may_approve');
    }

    /** Agrees to another price or another last day of the contract. Whoever may approve a material need not be allowed that. */
    public function mayAgree(Project $project): bool
    {
        return $this->mayAnswer($project, 'may_agree');
    }

    private function mayAnswer(Project $project, string $right): bool
    {
        return $this->isOutsider() && $this->memberProjects()->wherePivot($right, true)->whereKey($project->id)->exists();
    }

    /** Suppliers and the orders placed with them. */
    public function seesPurchases(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Buyer, Role::Storekeeper, Role::Finance);
    }

    public function editsPurchases(): bool
    {
        return $this->hasRole(Role::Director, Role::Buyer);
    }

    /** The buyer and finance see prices in the orders they work with, and nowhere else. */
    public function seesOrderPrices(): bool
    {
        return $this->seesCosts() || $this->hasRole(Role::Buyer, Role::Finance);
    }

    /** A waybill has the supplier's prices on it: it opens to those who receive the goods or see order prices. */
    public function seesWaybills(): bool
    {
        return $this->seesOrderPrices() || $this->keepsStock();
    }

    public function seesStock(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman, Role::Buyer, Role::Storekeeper, Role::Finance);
    }

    public function keepsStock(): bool
    {
        return $this->hasRole(Role::Storekeeper, Role::Estimator);
    }

    /** Who says which building the material in the store is for. */
    public function reservesStock(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Storekeeper);
    }

    /** Whether one building gives its material to another. Whoever may keep the store without this only asks for it. */
    public function decidesTransfers(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager);
    }

    /** A material outside the estimate is confirmed by the estimator. */
    public function approvesExtras(): bool
    {
        return $this->hasRole(Role::Estimator);
    }

    public function seesReports(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman);
    }

    public function writesReports(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Foreman);
    }

    /** Whose report it is matters too: see DailyReport::canBeApprovedBy(). */
    public function approvesReports(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager);
    }

    /** Invoices, payments and expenses. */
    public function seesMoney(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Buyer, Role::Finance);
    }

    /** What is in the cash box and in the bank. A page of nothing but sums. */
    public function seesCash(): bool
    {
        return $this->seesMoney() && $this->seesOrderPrices();
    }

    public function editsMoney(): bool
    {
        return $this->hasRole(Role::Director, Role::Finance);
    }

    /** Masters, crews and contractors: who they are, when they came and how much they have done. What they are paid only with seesWages(). */
    public function seesWorkers(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman, Role::Finance);
    }

    /** Their prices, what they have earned, been paid and are owed. */
    public function seesWages(): bool
    {
        return $this->seesWorkers() && ($this->seesCosts() || $this->hasRole(Role::Finance));
    }

    /** Writes who came, who did the work, and somebody new at the gate. */
    public function marksWorkers(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Foreman);
    }

    /** Writes the terms: finance only the price, see editsPrices(), and all the rest whoever leads the project, see editsTerms(). */
    public function editsDeals(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Finance);
    }

    /** With whom, for what work, how it is paid and in which days. A manager who does not see prices writes this, too. */
    public function editsTerms(): bool
    {
        return $this->editsDeals() && $this->editsTasks();
    }

    /** What a master is paid. */
    public function editsPrices(): bool
    {
        return $this->editsDeals() && $this->seesWages();
    }

    /** What the company owes to suppliers and for expenses, to masters and for machines. Everybody sees the part that is open to him, see StatementReport. */
    public function seesStatements(): bool
    {
        return $this->seesCash() || $this->seesWages();
    }

    /** What the customers still have to pay by their contracts, and what they have paid. */
    public function seesSettlements(): bool
    {
        return $this->seesContracts() && $this->seesMoney();
    }

    /** At least one of the reports. The customer has the cabinet, and never these. */
    public function seesSummary(): bool
    {
        return ! $this->isOutsider() && ($this->seesSale() || $this->seesStatements() || $this->seesSettlements());
    }

    /** Everybody who does some of the work. */
    public function seesTasks(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Estimator, Role::Foreman, Role::Buyer, Role::Storekeeper, Role::Finance);
    }

    /** The customer too: something may wait for an answer. */
    public function seesNotices(): bool
    {
        return $this->seesTasks() || $this->seesCabinet();
    }

    /** Gives out tasks and looks at how people work. */
    public function editsTasks(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager);
    }

    /** Visits to the site, and what has to be ready there before the work begins. The cost of that only with seesCosts(). */
    public function seesPreparations(): bool
    {
        return $this->seesTasks();
    }

    /** Plans them. How it goes is said by the one who answers for it too: see Preparation::canBeMovedBy(). */
    public function editsPreparations(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager);
    }

    /** The works with their days, how they go, and what they need. There are no prices in it. */
    public function seesSchedule(): bool
    {
        return $this->seesTasks();
    }

    /** Plans the works and approves the schedule. */
    public function editsSchedule(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager);
    }

    /** Everyone who works on projects. A customer has a few pages and no use for it. */
    public function searches(): bool
    {
        return $this->seesEstimates();
    }

    /** What the assistant is asked goes to a service abroad: the director allows it to each person by hand. It sees what the person sees and changes nothing. */
    public function usesAssistant(): bool
    {
        return $this->searches() && ($this->isDirector() || $this->can_use_assistant);
    }

    /** What the customer sees of a project. */
    public function seesCabinet(): bool
    {
        return $this->hasRole(Role::Director, Role::Manager, Role::Customer);
    }

    /** Opens something to a customer at all. In which project, see opensCabinet(). */
    public function editsCabinet(): bool
    {
        return $this->hasRole(Role::Manager, Role::Director);
    }

    /** What the customer sees of this project is the manager's business, and the director's where there is no manager. */
    public function opensCabinet(Project $project): bool
    {
        return $this->hasRole(Role::Manager) || $this->isDirector() && ! $project->hasPerson(Role::Manager);
    }

    /** A customer who does no work here. The cabinet is all they have. */
    public function isOutsider(): bool
    {
        return $this->hasRole(Role::Customer) && ! $this->seesEstimates();
    }

    /**
     * Every page that opens a project goes through this query. Tenders are left out unless the page asks for them,
     * and whoever has no right to see tenders never gets one.
     */
    public function visibleProjects(bool $tenders = false): Builder
    {
        return Project::query()
            ->when(! $tenders || ! $this->seesTenders(), fn (Builder $query) => $query->whereNotIn('projects.status', array_keys(Project::TENDERS)))
            ->when(! $this->isDirector(), fn (Builder $query) => $query->whereHas('members', fn (Builder $query) => $query->whereKey($this->id)));
    }
}
