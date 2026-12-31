<?php

namespace App\Http\Controllers;

use App\Models\Approval;
use App\Models\ApprovalOption;
use App\Models\Attachment;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\Contract;
use App\Models\DailyReport;
use App\Models\Drawing;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\MoneyOperation;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\SiteVisit;
use App\Models\Tender;
use App\Models\User;
use App\Support\Files;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AttachmentController extends Controller
{
    private const SAFE = ['X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox"];

    public function show(Request $request, int $id)
    {
        $file = Attachment::findOrFail($id);
        $name = $this->nameFor($request->user(), $file) ?? abort(404);
        $path = Files::found($file->path);
        // The browser does not keep it: once the person has signed out, the Back button must not bring it back.
        $headers = [...self::SAFE, 'Content-Type' => $file->mime, 'Cache-Control' => 'private, no-store'];
        if ($file->mime === 'application/pdf') {
            // The browser's own PDF viewer does not open inside a sandbox.
            unset($headers['Content-Security-Policy']);
        }

        return $file->isShownInBrowser()
            ? Storage::disk('local')->response($path, $name, $headers)
            : Storage::disk('local')->download($path, $name === $file->original_name ? $file->safeName() : $name, $headers);
    }

    /**
     * The small copy of a photo, for an album. The browser keeps it, but asks each time whether the person may still see it.
     * What lies under one path never changes, only the name depends on the person.
     */
    public function tile(Request $request, int $id)
    {
        $file = Attachment::findOrFail($id);
        $name = $this->nameFor($request->user(), $file) ?? abort(404);
        $path = $file->tile() ?? abort(404);
        $headers = [...self::SAFE, 'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-cache'];
        $answer = response('', 200, $headers)->setEtag(sha1("{$path} {$name}"));

        return $answer->isNotModified($request) ? $answer : Storage::disk('local')->response($path, $name, [...$headers, 'ETag' => $answer->getEtag()]);
    }

    /**
     * A file is as visible as the document it belongs to, and a waybill only with a right of its own.
     *
     * @return ?string under which name the person gets it. Null if they may not see it
     */
    private function nameFor(User $user, Attachment $file): ?string
    {
        $owner = $file->attachable;
        $visible = match (true) {
            $owner instanceof Receipt => $user->seesStock() && $user->seesWaybills() && Receipt::visibleTo($user)->whereKey($owner->id)->exists(),
            $owner instanceof MaterialRequestLine => $user->seesRequests() && MaterialRequest::visibleTo($user)->whereKey($owner->request_id)->exists(),
            $owner instanceof DailyReport => $user->seesReports() && DailyReport::visibleTo($user)->whereKey($owner->id)->exists(),
            $owner instanceof Project => ($user->editsProjects() || ($user->seesCabinet() && $file->visible_to_customer)) && $user->visibleProjects()->whereKey($owner->id)->exists(),
            $owner instanceof Tender => $user->seesTenders() && $user->visibleProjects(tenders: true)->whereKey($owner->project_id)->exists(),
            $owner instanceof Drawing => $user->checksDrawings() && $user->visibleProjects(tenders: true)->whereKey($owner->project_id)->exists(),
            $owner instanceof SiteVisit => $user->seesPreparations() && $user->visibleProjects(tenders: true)->whereKey($owner->project_id)->exists(),
            $owner instanceof Preparation => $user->seesPreparations() && Preparation::visibleTo($user)->whereKey($owner->id)->exists(),
            $owner instanceof ApprovalOption => Approval::visibleTo($user)->whereKey($owner->approval_id)->exists(),
            $owner instanceof Approval => Approval::visibleTo($user)->whereKey($owner->id)->exists(),
            $owner instanceof Contract => $user->seesContracts() && $user->visibleProjects()->whereKey($owner->project_id)->exists(),
            // Of a request the customer gets what was sent with it, and of a paper that somebody there has signed all of it: sums stand on it.
            $owner instanceof Change => Change::visibleTo($user)->whereKey($owner->id)->exists() && ($user->seesChanges() || $user->isOutsider() && $file->visible_to_customer),
            $owner instanceof ChangeAnswer => Change::visibleTo($user)->whereKey($owner->change_id)->exists() && ($user->seesChanges() && $user->seesSale() || $user->isOutsider()),
            // The paper shows every project and every price of the invoice.
            $owner instanceof Invoice => $user->seesMoney() && $user->seesOrderPrices() && Invoice::visibleTo($user)->whereKey($owner->id)->exists() && $owner->isWholeFor($user),
            $owner instanceof Expense => $user->seesMoney() && $user->seesOrderPrices() && Expense::visibleTo($user)->whereKey($owner->id)->exists(),
            // What people earn, and what the customer has paid.
            $owner instanceof MoneyOperation => match ($owner->kind) { 'performer_payment' => $user->seesMoney() && $user->seesWages(), 'customer_income' => $user->seesCash(), default => false } && $owner->isWithin($user->visibleProjects()->pluck('projects.id')->all()),
            default => false,
        };
        // The names were given by the staff and may say something that is not for the customer: a supplier, a price.
        if ($visible) {
            $isPlain = $owner instanceof Approval || $owner instanceof ApprovalOption || $owner instanceof Change || $owner instanceof ChangeAnswer;

            return $user->isOutsider() && $isPlain ? $file->plainName() : $file->original_name;
        }

        return $owner instanceof DailyReport && $this->isOpenPhoto($user, $file, $owner) ? $file->plainName() : null;
    }

    /** Opened to the customer by the manager. */
    private function isOpenPhoto(User $user, Attachment $file, DailyReport $report): bool
    {
        return $user->seesCabinet() && $file->visible_to_customer && DailyReport::current()->where('status', 'approved')->whereKey($report->id)->exists() && $user->visibleProjects()->whereKey($report->project_id)->exists();
    }
}
