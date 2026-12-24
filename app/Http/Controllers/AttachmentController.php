<?php

namespace App\Http\Controllers;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\DailyReport;
use App\Models\Drawing;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\SiteVisit;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AttachmentController extends Controller
{
    /** A file is as visible as the document it belongs to, and a waybill only with a right of its own. */
    public function show(Request $request, int $id)
    {
        $file = Attachment::findOrFail($id);
        $user = $request->user();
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
            $owner instanceof Contract => $user->seesContracts() && $user->visibleProjects()->whereKey($owner->project_id)->exists(),
            // The paper shows every project and every price of the invoice.
            $owner instanceof Invoice => $user->seesMoney() && $user->seesOrderPrices() && Invoice::visibleTo($user)->whereKey($owner->id)->exists() && $owner->isWholeFor($user),
            $owner instanceof Expense => $user->seesMoney() && $user->seesOrderPrices() && Expense::visibleTo($user)->whereKey($owner->id)->exists(),
            default => false,
        };
        $name = $file->original_name;
        if (! $visible && $owner instanceof DailyReport && $this->isOpenPhoto($user, $file, $owner)) {
            // The name was given on the site and may say something that is not for the customer.
            [$visible, $name] = [true, "foto-{$file->id}.jpg"];
        }
        abort_unless($visible, 404);

        $headers = ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if ($file->mime !== 'application/pdf') {
            // The browser's own PDF viewer does not open inside a sandbox.
            $headers['Content-Security-Policy'] = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";
        }

        return $file->isShownInBrowser()
            ? Storage::disk('local')->response($file->path, $name, $headers)
            : Storage::disk('local')->download($file->path, $file->safeName(), $headers);
    }

    /** Opened to the customer by the manager. */
    private function isOpenPhoto(User $user, Attachment $file, DailyReport $report): bool
    {
        return $user->seesCabinet() && $file->visible_to_customer && $report->status === 'approved' && $user->visibleProjects()->whereKey($report->project_id)->exists();
    }
}
