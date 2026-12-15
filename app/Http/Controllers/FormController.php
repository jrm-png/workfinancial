<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Form;
use App\Models\WorkPlan;
use App\Models\FinancialPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Http;

class FormController extends Controller
{
public function create()
{
    $dropdownOptions = DB::table('dropdown_settings')
        ->get()
        ->groupBy('type');

    return view('plans.create', compact('dropdownOptions'));
}

public function store(Request $request)
{
    $settings = DB::table('settings')->first();
    $now = now();

    if (!$settings || !$settings->submission_start || !$settings->submission_end ||
        $now->lt($settings->submission_start) || $now->gt($settings->submission_end)) {
        return back()->with('error', 'Submissions are currently closed.');
    }

    $status = $request->input('status', 'pending');
    $apiEndpoint = 'http://54.255.221.225/ReceiverWFP.php';

    try {
        DB::transaction(function () use ($request, $status, $apiEndpoint) {

            $form = Form::create([
                'form_ref'      => 'REF-' . strtoupper(Str::random(8)),
                'year'          => $request->year,
                'department_id' => auth()->user()->department_id,
                'status'        => $status,
                'created_by'    => auth()->user()->responsibility_center,
            ]);

            $common = $request->input('common_wp');

            if ($request->has('workplans')) {
                foreach ($request->workplans as $index => $wpData) {

                    if ($status !== 'draft' && empty($wpData['strategic_initiatives'])) continue;

                    $currentFilePaths = [];

                    if ($request->hasFile("workplans.{$index}.attachments")) {
                        foreach ($request->file("workplans.{$index}.attachments") as $file) {
                            $fileName = time() . '_' . $file->getClientOriginalName();

                            try {
                                $response = Http::attach(
                                    'attachment_file',
                                    file_get_contents($file->getRealPath()),
                                    $fileName
                                )->post($apiEndpoint);

                                if ($response->successful()) {
                                    $currentFilePaths[] = 'uploads/' . $fileName;
                                } else {
                                    throw new \Exception("Failed to upload file to S3 API: " . $file->getClientOriginalName());
                                }
                            } catch (\Exception $e) {
                                throw new \Exception("S3 API Error: " . $e->getMessage());
                            }
                        }
                    }

                    $unitType = $wpData['unit_type'] ?? 'number';
                    $isPercentage = ($unitType === 'percent'
                        || (isset($wpData['percentage']) && (int) $wpData['percentage'] === 1)) ? 1 : 0;

                    $formatQuarterTarget = function ($val) use ($isPercentage) {
                        $clean = trim(str_replace(',', '', (string) ($val ?? '0')));
                        if ($clean === '') {
                            return $isPercentage ? '0%' : 0;
                        }
                        $numericPart = rtrim($clean, '%');
                        return $isPercentage ? $numericPart . '%' : $numericPart;
                    };

                    $workplan = WorkPlan::create([
                        'form_id'               => $form->id,
                        'user_id'               => auth()->id(),
                        'sort_order'            => $index,
                        'strategic_perspective' => $common['strategic_perspective'] ?? null,
                        'major_program'         => $common['major_program'] ?? null,
                        'strategic_objective'   => $common['strategic_objective'] ?? null,
                        'strategic_measure'     => $common['strategic_measure'] ?? null,
                        'strategic_initiatives' => $wpData['strategic_initiatives'] ?? null,
                        'success_indicator'     => $wpData['success_indicator'] ?? null,
                        'unit_type'             => $unitType,
                        'percentage'            => $isPercentage,
                        'q1'                    => $formatQuarterTarget($wpData['q1'] ?? 0),
                        'q2'                    => $formatQuarterTarget($wpData['q2'] ?? 0),
                        'q3'                    => $formatQuarterTarget($wpData['q3'] ?? 0),
                        'q4'                    => $formatQuarterTarget($wpData['q4'] ?? 0),
                        'status'                => $status,
                        'year'                  => $request->year,
                        'r_center'              => auth()->user()->responsibility_center,
                        'department'            => auth()->user()->operating_department,
                        'attachments'           => !empty($currentFilePaths) ? json_encode($currentFilePaths) : null,
                        'remarks'               => $wpData['remarks'] ?? null,
                    ]);

                    if (isset($wpData['financials'])) {
                        foreach ($wpData['financials'] as $fp) {
                            if (empty($fp['account_title']) && empty($fp['funds'])) continue;

                            FinancialPlan::create([
                                'form_id'       => $form->id,
                                'workplan_id'   => $workplan->id,
                                'user_id'       => auth()->id(),
                                'funds'         => $fp['funds'] ?? null,
                                'programs'      => $common['major_program'] ?? null,
                                'expense_class' => $fp['expense_class'] ?? null,
                                'projects'      => $wpData['strategic_initiatives'] ?? null,
                                'account_title' => $fp['account_title'] ?? null,
                                'activity'      => $fp['activity'] ?? null,
                                'description'   => $fp['description'] ?? null,
                                'q1'            => $fp['q1'] ?? 0,
                                'q2'            => $fp['q2'] ?? 0,
                                'q3'            => $fp['q3'] ?? 0,
                                'q4'            => $fp['q4'] ?? 0,
                                'year'          => $request->year,
                                'r_center'      => auth()->user()->responsibility_center,
                                'department'    => auth()->user()->operating_department,
                            ]);
                        }
                    }
                }
            }
        });

    } catch (\Exception $e) {
        return back()->with('error', 'Error occurred: ' . $e->getMessage());
    }

    $msg = ($status === 'draft') ? 'Plan saved as draft.' : 'Plan submitted successfully!';
    return redirect()->route('workplan.list')->with('success', $msg);
}

public function save(Request $request, $id)
{
    $form = Form::findOrFail($id);
    $user = auth()->user();

    $role = strtoupper(trim((string) $user->role));
    $isProtectedRole = in_array($role, ['ADMIN', 'FINANCE', 'MONITOR'], true);

    $status = $request->input('status', 'draft');
    $apiEndpoint = 'http://54.255.221.225/ReceiverWFP.php';

    try {
        DB::transaction(function () use (
            $request,
            $form,
            $user,
            $isProtectedRole,
            $status,
            $apiEndpoint
        ) {
            $form->update([
                'year' => $request->year,
                'status' => $status,
            ]);

            $common = $request->input('common_wp', []);

            $keptWorkplanIds = [];
            $keptFinancialIds = [];

            $latestWorkplan = WorkPlan::where('form_id', $form->id)
                ->orderByDesc('id')
                ->first();

            $latestFinancial = FinancialPlan::where('form_id', $form->id)
                ->orderByDesc('id')
                ->first();

            $defaultUserId = $latestWorkplan->user_id
                ?? $latestFinancial?->user_id
                ?? $form->created_by
                ?? $user->id;

            $defaultRCenter = $latestWorkplan->r_center
                ?? $latestFinancial?->r_center
                ?? $user->responsibility_center;

            $defaultDepartment = $latestWorkplan->department
                ?? $latestFinancial?->department
                ?? $user->operating_department;

            if ($request->has('workplans')) {
                foreach ($request->input('workplans', []) as $index => $wpData) {
                    if (
                        $status !== 'draft'
                        && empty($wpData['strategic_initiatives'])
                    ) {
                        continue;
                    }

                    $workplan = null;

                    if (!empty($wpData['id'])) {
                        $workplan = WorkPlan::where('form_id', $form->id)
                            ->where('id', $wpData['id'])
                            ->first();
                    }

                    $currentFilePaths = $wpData['existing_attachments'] ?? [];

                    if (!is_array($currentFilePaths)) {
                        $currentFilePaths = [];
                    }

                    if ($request->hasFile("workplans.{$index}.attachments")) {
                        foreach (
                            $request->file("workplans.{$index}.attachments")
                            as $file
                        ) {
                            $fileName = time() . '_' .
                                uniqid() . '_' .
                                $file->getClientOriginalName();

                            try {
                                $response = Http::attach(
                                    'attachment_file',
                                    file_get_contents($file->getRealPath()),
                                    $fileName
                                )->post($apiEndpoint);

                                if (!$response->successful()) {
                                    throw new \Exception(
                                        "Failed to upload file: " .
                                        $file->getClientOriginalName()
                                    );
                                }

                                $currentFilePaths[] = 'uploads/' . $fileName;
                            } catch (\Exception $e) {
                                throw new \Exception(
                                    'ReceiverWFP Error: ' . $e->getMessage()
                                );
                            }
                        }
                    }

                    $unitType = $wpData['unit_type'] ?? 'number';
                    $isPercentage = ($unitType === 'percent'
                        || (isset($wpData['percentage']) && (int) $wpData['percentage'] === 1)) ? 1 : 0;

                    $formatQuarterTarget = function ($val) use ($isPercentage) {
                        $clean = trim(str_replace(',', '', (string) ($val ?? '0')));
                        if ($clean === '') {
                            return $isPercentage ? '0%' : 0;
                        }
                        $numericPart = rtrim($clean, '%');
                        return $isPercentage ? $numericPart . '%' : $numericPart;
                    };

                    $workplanData = [
                        'form_id' => $form->id,
                        'sort_order' => $index,
                        'strategic_perspective' =>
                            $common['strategic_perspective'] ?? null,
                        'major_program' =>
                            $common['major_program'] ?? null,
                        'strategic_objective' =>
                            $common['strategic_objective'] ?? null,
                        'strategic_measure' =>
                            $common['strategic_measure'] ?? null,
                        'strategic_initiatives' =>
                            $wpData['strategic_initiatives'] ?? null,
                        'success_indicator' =>
                            $wpData['success_indicator'] ?? null,
                        'unit_type' => $unitType,
                        'percentage' => $isPercentage,
                        'q1' => $formatQuarterTarget($wpData['q1'] ?? 0),
                        'q2' => $formatQuarterTarget($wpData['q2'] ?? 0),
                        'q3' => $formatQuarterTarget($wpData['q3'] ?? 0),
                        'q4' => $formatQuarterTarget($wpData['q4'] ?? 0),
                        'status' => $status,
                        'year' => $request->year,
                        'remarks' => $wpData['remarks'] ?? null,
                        'attachments' => !empty($currentFilePaths)
                            ? json_encode(array_values($currentFilePaths))
                            : null,
                    ];

                    if ($isProtectedRole) {
                        if ($workplan) {
                            $workplanData['user_id'] = $workplan->user_id;
                            $workplanData['r_center'] = $workplan->r_center;
                            $workplanData['department'] = $workplan->department;
                        } else {
                            $workplanData['user_id'] = $defaultUserId;
                            $workplanData['r_center'] = $defaultRCenter;
                            $workplanData['department'] = $defaultDepartment;
                        }
                    } else {
                        $workplanData['user_id'] = $user->id;
                        $workplanData['r_center'] =
                            $user->responsibility_center;
                        $workplanData['department'] =
                            $user->operating_department;
                    }

                    if ($workplan) {
                        $workplan->update($workplanData);
                    } else {
                        $workplan = WorkPlan::create($workplanData);
                    }

                    $keptWorkplanIds[] = $workplan->id;

                    if (isset($wpData['financials'])) {
                        foreach ($wpData['financials'] as $fp) {
                            if (
                                empty($fp['account_title'])
                                && empty($fp['funds'])
                            ) {
                                continue;
                            }

                            $financial = null;

                            if (!empty($fp['id'])) {
                                $financial = FinancialPlan::where(
                                    'form_id',
                                    $form->id
                                )
                                    ->where('id', $fp['id'])
                                    ->first();
                            }

                            $financialData = [
                                'form_id' => $form->id,
                                'workplan_id' => $workplan->id,
                                'funds' => $fp['funds'] ?? null,
                                'programs' =>
                                    $common['major_program'] ?? null,
                                'expense_class' =>
                                    $fp['expense_class'] ?? null,
                                'projects' =>
                                    $wpData['strategic_initiatives'] ?? null,
                                'account_title' =>
                                    $fp['account_title'] ?? null,
                                'activity' => $fp['activity'] ?? null,
                                'description' => $fp['description'] ?? null,
                                'q1' => str_replace(',', '', $fp['q1'] ?? 0),
                                'q2' => str_replace(',', '', $fp['q2'] ?? 0),
                                'q3' => str_replace(',', '', $fp['q3'] ?? 0),
                                'q4' => str_replace(',', '', $fp['q4'] ?? 0),
                                'year' => $request->year,
                            ];

                            if ($isProtectedRole) {
                                if ($financial) {
                                    $financialData['user_id'] =
                                        $financial->user_id;
                                    $financialData['r_center'] =
                                        $financial->r_center;
                                    $financialData['department'] =
                                        $financial->department;
                                } else {
                                    $financialData['user_id'] =
                                        $workplan->user_id
                                        ?? $defaultUserId;

                                    $financialData['r_center'] =
                                        $workplan->r_center
                                        ?? $defaultRCenter;

                                    $financialData['department'] =
                                        $workplan->department
                                        ?? $defaultDepartment;
                                }
                            } else {
                                $financialData['user_id'] = $user->id;
                                $financialData['r_center'] =
                                    $user->responsibility_center;
                                $financialData['department'] =
                                    $user->operating_department;
                            }

                            if ($financial) {
                                $financial->update($financialData);
                            } else {
                                $financial = FinancialPlan::create(
                                    $financialData
                                );
                            }

                            $keptFinancialIds[] = $financial->id;
                        }
                    }
                }
            }

            $form->workPlans()
                ->whereNotIn('id', $keptWorkplanIds)
                ->delete();

            $form->financialPlans()
                ->whereNotIn('id', $keptFinancialIds)
                ->delete();
        });

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Plan saved successfully!',
            ]);
        }

        return redirect()->back()->with(
            'success',
            'Plan saved successfully!'
        );
    } catch (\Exception $e) {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }

        return back()->with('error', 'Error occurred: ' . $e->getMessage());
    }
}

public function update(Request $request, $id)
{
    $form = Form::findOrFail($id);
    $user = auth()->user();

    $role = strtoupper(trim((string) $user->role));
    $isProtectedRole = in_array($role, ['ADMIN', 'FINANCE', 'MONITOR'], true);

    $status = $request->input('status', 'revised');
    $apiEndpoint = 'http://54.255.221.225/ReceiverWFP.php';

    try {
        DB::transaction(function () use (
            $request,
            $form,
            $user,
            $isProtectedRole,
            $status,
            $apiEndpoint
        ) {
            $form->update([
                'year' => $request->year,
                'status' => $status,
            ]);

            $common = $request->input('common_wp', []);

            $keptWorkplanIds = [];
            $keptFinancialIds = [];

            $latestWorkplan = WorkPlan::where('form_id', $form->id)
                ->orderByDesc('id')
                ->first();

            $latestFinancial = FinancialPlan::where('form_id', $form->id)
                ->orderByDesc('id')
                ->first();

            $defaultUserId = $latestWorkplan->user_id
                ?? $latestFinancial?->user_id
                ?? $form->created_by
                ?? $user->id;

            $defaultRCenter = $latestWorkplan->r_center
                ?? $latestFinancial?->r_center
                ?? $user->responsibility_center;

            $defaultDepartment = $latestWorkplan->department
                ?? $latestFinancial?->department
                ?? $user->operating_department;

            foreach ($request->input('workplans', []) as $index => $wpData) {
                if (
                    $status !== 'draft'
                    && empty($wpData['strategic_initiatives'])
                ) {
                    continue;
                }

                $workplan = null;

                if (!empty($wpData['id'])) {
                    $workplan = WorkPlan::where('form_id', $form->id)
                        ->where('id', $wpData['id'])
                        ->first();
                }

                $currentFilePaths = $wpData['existing_attachments'] ?? [];

                if (!is_array($currentFilePaths)) {
                    $currentFilePaths = [];
                }

                if ($request->hasFile("workplans.{$index}.attachments")) {
                    foreach (
                        $request->file("workplans.{$index}.attachments")
                        as $file
                    ) {
                        $fileName = time() . '_' .
                            uniqid() . '_' .
                            $file->getClientOriginalName();

                        try {
                            $response = Http::attach(
                                'attachment_file',
                                file_get_contents($file->getRealPath()),
                                $fileName
                            )->post($apiEndpoint);

                            if (!$response->successful()) {
                                throw new \Exception(
                                    'Failed to upload file: ' .
                                    $file->getClientOriginalName()
                                );
                            }

                            $currentFilePaths[] = 'uploads/' . $fileName;
                        } catch (\Exception $e) {
                            throw new \Exception(
                                'ReceiverWFP Error: ' . $e->getMessage()
                            );
                        }
                    }
                }

                $unitType = $wpData['unit_type'] ?? 'number';
                $isPercentage = ($unitType === 'percent'
                    || (isset($wpData['percentage']) && (int) $wpData['percentage'] === 1)) ? 1 : 0;

                $formatQuarterTarget = function ($val) use ($isPercentage) {
                    $clean = trim(str_replace(',', '', (string) ($val ?? '0')));
                    if ($clean === '') {
                        return $isPercentage ? '0%' : 0;
                    }
                    $numericPart = rtrim($clean, '%');
                    return $isPercentage ? $numericPart . '%' : $numericPart;
                };

                $workplanData = [
                    'form_id' => $form->id,
                    'sort_order' => $index,
                    'strategic_perspective' =>
                        $common['strategic_perspective'] ?? null,
                    'major_program' => $common['major_program'] ?? null,
                    'strategic_objective' =>
                        $common['strategic_objective'] ?? null,
                    'strategic_measure' =>
                        $common['strategic_measure'] ?? null,
                    'strategic_initiatives' =>
                        $wpData['strategic_initiatives'] ?? null,
                    'success_indicator' =>
                        $wpData['success_indicator'] ?? null,
                    'unit_type' => $unitType,
                    'percentage' => $isPercentage,
                    'q1' => $formatQuarterTarget($wpData['q1'] ?? 0),
                    'q2' => $formatQuarterTarget($wpData['q2'] ?? 0),
                    'q3' => $formatQuarterTarget($wpData['q3'] ?? 0),
                    'q4' => $formatQuarterTarget($wpData['q4'] ?? 0),
                    'status' => $status,
                    'year' => $request->year,
                    'remarks' => $wpData['remarks'] ?? null,
                    'attachments' => !empty($currentFilePaths)
                        ? json_encode(array_values($currentFilePaths))
                        : null,
                ];

                if ($isProtectedRole) {
                    if ($workplan) {
                        $workplanData['user_id'] = $workplan->user_id;
                        $workplanData['r_center'] = $workplan->r_center;
                        $workplanData['department'] = $workplan->department;
                    } else {
                        $workplanData['user_id'] = $defaultUserId;
                        $workplanData['r_center'] = $defaultRCenter;
                        $workplanData['department'] = $defaultDepartment;
                    }
                } else {
                    $workplanData['user_id'] = $user->id;
                    $workplanData['r_center'] =
                        $user->responsibility_center;
                    $workplanData['department'] =
                        $user->operating_department;
                }

                if ($workplan) {
                    $workplan->update($workplanData);
                } else {
                    $workplan = WorkPlan::create($workplanData);
                }

                $keptWorkplanIds[] = $workplan->id;

                foreach ($wpData['financials'] ?? [] as $fp) {
                    if (
                        empty($fp['account_title'])
                        && empty($fp['funds'])
                    ) {
                        continue;
                    }

                    $financial = null;

                    if (!empty($fp['id'])) {
                        $financial = FinancialPlan::where(
                            'form_id',
                            $form->id
                        )
                            ->where('id', $fp['id'])
                            ->first();
                    }

                    $financialData = [
                        'form_id' => $form->id,
                        'workplan_id' => $workplan->id,
                        'funds' => $fp['funds'] ?? null,
                        'programs' => $common['major_program'] ?? null,
                        'expense_class' => $fp['expense_class'] ?? null,
                        'projects' =>
                            $wpData['strategic_initiatives'] ?? null,
                        'account_title' => $fp['account_title'] ?? null,
                        'activity' => $fp['activity'] ?? null,
                        'description' => $fp['description'] ?? null,
                        'q1' => str_replace(',', '', $fp['q1'] ?? 0),
                        'q2' => str_replace(',', '', $fp['q2'] ?? 0),
                        'q3' => str_replace(',', '', $fp['q3'] ?? 0),
                        'q4' => str_replace(',', '', $fp['q4'] ?? 0),
                        'year' => $request->year,
                    ];

                    if ($isProtectedRole) {
                        if ($financial) {
                            $financialData['user_id'] = $financial->user_id;
                            $financialData['r_center'] = $financial->r_center;
                            $financialData['department'] =
                                $financial->department;
                        } else {
                            $financialData['user_id'] =
                                $workplan->user_id ?? $defaultUserId;

                            $financialData['r_center'] =
                                $workplan->r_center ?? $defaultRCenter;

                            $financialData['department'] =
                                $workplan->department ?? $defaultDepartment;
                        }
                    } else {
                        $financialData['user_id'] = $user->id;
                        $financialData['r_center'] =
                            $user->responsibility_center;
                        $financialData['department'] =
                            $user->operating_department;
                    }

                    if ($financial) {
                        $financial->update($financialData);
                    } else {
                        $financial = FinancialPlan::create($financialData);
                    }

                    $keptFinancialIds[] = $financial->id;
                }
            }

            $form->workPlans()
                ->whereNotIn('id', $keptWorkplanIds)
                ->delete();

            $form->financialPlans()
                ->whereNotIn('id', $keptFinancialIds)
                ->delete();
        });

        return redirect()
            ->route('workplan.list')
            ->with('success', 'Plan updated successfully!');
    } catch (\Exception $e) {
        return redirect()
            ->back()
            ->withInput()
            ->with('error', 'Error occurred: ' . $e->getMessage());
    }
}




    public function show($id)
    {
        $form = Form::with(['workPlans', 'financialPlans', 'user.department'])->findOrFail($id);
        return view('plans.show', compact('form'));
    }



public function settings()
{
    if (!in_array(auth()->user()->role, ['admin', 'MONITOR'])) {
        abort(403, 'Unauthorized access.');
    }

    $settings = DB::table('settings')->first();
    $users = \App\Models\User::where('role', '!=', 'admin')->get();
    
    $dropdowns = DB::table('dropdown_settings')
        ->orderBy('type')
        ->orderBy('value')
        ->get()
        ->groupBy('type'); 

    return view('admin.settings', compact('settings', 'users', 'dropdowns'));
}

public function storeDropdownItem(Request $request)
{
    if (!in_array(auth()->user()->role, ['admin', 'MONITOR'])) { abort(403); }

    $request->validate([
        'type' => 'required|string',
        'value' => 'required|string|max:255',
    ]);

    DB::table('dropdown_settings')->insert([
        'type' => $request->type,
        'value' => trim($request->value),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return back()->with('success', 'New dropdown option added successfully!');
}

public function deleteDropdownItem($id)
{
    if (!in_array(auth()->user()->role, ['admin', 'MONITOR'])) { abort(403); }

    DB::table('dropdown_settings')->where('id', $id)->delete();

    return back()->with('success', 'Dropdown option removed successfully!');
}


public function updateSettings(Request $request)
{
    DB::table('settings')->updateOrInsert(
        ['id' => 1],
        [
            'submission_start' => $request->submission_start,
            'submission_end' => $request->submission_end,
            'is_viewing_open' => $request->has('is_viewing_open'),
            'updated_at' => now()
        ]
    );

    return back()->with('success', 'Global settings updated!');
}

public function exportView()
{
    $centers = DB::table('workplan')
    ->distinct()
    ->pluck('r_center')
    ->sort()
    ->values();
    return view('plans.export_center', compact('centers'));
}

public function generatePdf(Request $request)
{

    ini_set('memory_limit', '1024M');

    $center = $request->r_center;
    $year = $request->year;
    $mode = $request->report_mode; // 'detailed' or 'summary'
    
    // Base Queries
    $wpQuery = WorkPlan::where('year', $year);
    $fpQuery = FinancialPlan::where('year', $year);

    //   OPERATING DEPARTMENT & ALL CENTERS FILTER HANDLING
    if ($center !== 'ALL') {
        if (str_contains($center, ',')) {
            $centersArray = explode(',', $center);
            $wpQuery->whereIn('r_center', $centersArray);
            $fpQuery->whereIn('r_center', $centersArray);
        } else {
            $wpQuery->where('r_center', $center);
            $fpQuery->where('r_center', $center);
        }
    }

    if ($mode === 'summary') {
        $selectedSumCols = $request->sum_cols ?? [];
        $summaryGroupBy = $request->summary_group_by === 'r_center' ? ['r_center'] : [];
        
        foreach($selectedSumCols as $col) {
            if(!in_array($col, ['amount', 'quarterly'])) {
                $summaryGroupBy[] = $col;
            }
        }

        if (str_contains($center, ',') && !in_array('r_center', $summaryGroupBy)) {
            $summaryGroupBy[] = 'r_center';
        }

        $summaryData = $fpQuery->select($summaryGroupBy)
            ->selectRaw('SUM(q1) as total_q1, SUM(q2) as total_q2, SUM(q3) as total_q3, SUM(q4) as total_q4')
            ->selectRaw('SUM(q1+q2+q3+q4) as grand_total')
            ->groupBy($summaryGroupBy)
            ->get();

            $rcBreakdown = $approvedFinancials->flatten()->groupBy(function($item) {
                return strtoupper($item->r_center);
            })->map(function($items) {
                return [
                    'mooe' => $items->filter(fn($i) => strtoupper($i->expense_class) === 'MOOE')
                                    ->sum(fn($i) => ($i->q1 ?? 0) + ($i->q2 ?? 0) + ($i->q3 ?? 0) + ($i->q4 ?? 0)),
                    'co'   => $items->filter(fn($i) => strtoupper($i->expense_class) === 'CO')
                                    ->sum(fn($i) => ($i->q1 ?? 0) + ($i->q2 ?? 0) + ($i->q3 ?? 0) + ($i->q4 ?? 0)),
                    'ps'   => $items->filter(fn($i) => strtoupper($i->expense_class) === 'PS')
                                    ->sum(fn($i) => ($i->q1 ?? 0) + ($i->q2 ?? 0) + ($i->q3 ?? 0) + ($i->q4 ?? 0)),
                ];
            });

        $data = [
            'report_mode' => 'summary',
            'summaryData' => $summaryData,
            'selectedSumCols' => $selectedSumCols,
        ];


    } else {
        // DETAILED MODE
        $wp_group = $request->wp_group_by ?? 'none';
        $fp_group = $request->fp_group_by ?? 'none';

        // Sort BEFORE get()
        $workplans = $wpQuery
            ->orderBy('created_at', 'asc')
            ->get();

        $financials = $fpQuery
            ->orderBy('id', 'asc')
            ->get();

        // Then group them
        $wpData = $wp_group !== 'none'
            ? $workplans->groupBy($wp_group)
            : collect(['All Records' => $workplans]);

        $fpData = $fp_group !== 'none'
            ? $financials->groupBy($fp_group)
            : collect(['All Records' => $financials]);

        $data = [
            'report_mode' => 'detailed',
            'wpData' => $wpData,
            'fpData' => $fpData,
            'wp_group_label' => $wp_group,
            'fp_group_label' => $fp_group,
            'selectedWpCols' => $request->cols_wp ?? [],
            'selectedFpCols' => $request->cols_fp ?? [],
            'workplans' => $workplans,
            'financialsByForm' => $financials->groupBy('form_id'),
        ];
    }

     if (str_contains($center, ',')) {
        $data['r_center'] = auth()->user()->operating_department . ' DEPT (COMBINED)';
    } else {
        $data['r_center'] = $center;
    }

    // Common Data
    $data['year'] = $year;
    $data['report_type'] = $request->report_type;
    $data['layout'] = $request->layout_mode;
    $data['sigs'] = [
        'prep_show' => $request->has('sig_prep_show'),
        'prep_name' => $request->sig_prep_name, 'prep_pos' => $request->sig_prep_pos,
        'rev_show' => $request->has('sig_rev_show'),
        'rev_name' => $request->sig_rev_name, 'rev_pos' => $request->sig_rev_pos,
        'app_show' => $request->has('sig_app_show'),
        'app_name' => $request->sig_app_name, 'app_pos' => $request->sig_app_pos,
    ];

    if (!isset($data['rcTotalsTracker'])) {
        $data['rcTotalsTracker'] = $financials ?? collect();
    }

    return PDF::loadView('plans.pdf_template', $data)
        ->setPaper('a4', 'landscape')
        ->stream('Report.pdf');
}

public function destroy($id) // $id dito ay ang Form ID
{
    return DB::transaction(function () use ($id) {
        $form = Form::findOrFail($id);

        // delet
        WorkPlan::where('form_id', $form->id)->delete();
        FinancialPlan::where('form_id', $form->id)->delete();
        
        // Burahin ang main form
        $form->delete();

        return response()->json(['message' => 'Deleted everything successfully']);
    });
}


public function index() 
{
    $user = auth()->user();

    if (in_array(strtolower($user->role), ['admin', 'monitor', 'finance'])) {
        $workPlans = \App\Models\WorkPlan::all();
    } elseif (strtoupper($user->role) === 'DEPARTMENT MANAGER' && strtoupper($user->operating_department) === 'OGM') {
        $targetRCs = ['OGM', 'OAGM', 'SMO', 'PIU', 'IAD', 'LAD', 'PPIMD', 'BOD', 'OGM'];
        $workPlans = \App\Models\WorkPlan::whereIn('r_center', $targetRCs)->get();
    } elseif (strtoupper($user->role) === 'DEPARTMENT MANAGER' && strtoupper($user->operating_department) === 'ERD') {
        $targetRCs = ['CPD', 'ED', 'SMD', 'ECO', 'ERD'];
        $workPlans = \App\Models\WorkPlan::whereIn('r_center', $targetRCs)->get();
    } elseif (strtoupper($user->role) === 'DEPARTMENT MANAGER' && strtoupper($user->operating_department) === 'RMDD') {
        $targetRCs = ['PDMED', 'CDD', 'ELRD', 'RMDD'];
        $workPlans = \App\Models\WorkPlan::whereIn('r_center', $targetRCs)->get();
    } elseif (strtoupper($user->role) === 'DEPARTMENT MANAGER' && strtoupper($user->operating_department) === 'MSD') {
        $targetRCs = ['ADMIN', 'FINANCE', 'MSD'];
        $workPlans = \App\Models\WorkPlan::whereIn('r_center', $targetRCs)->get();
    } else {
        $workPlans = \App\Models\WorkPlan::where('r_center', $user->responsibility_center)->get(); 
    }
    
    $workPlans = $workPlans->sortBy('created_at')->unique('form_id')->values();


    $availableStatuses = $workPlans->pluck('status')->unique()->filter()->toArray();
    $availableYears = $workPlans->pluck('year')->unique()->filter()->sort()->toArray();

    $settings = \DB::table('settings')->where('id', 1)->first(); 

    return view('workplan.list', compact('workPlans', 'settings', 'availableStatuses', 'availableYears'));
}

public function dashboard(\Illuminate\Http\Request $request)
{
    $settings = DB::table('settings')->where('id', 1)->first();

    $availableYears = \App\Models\WorkPlan::whereNotNull('year')
        ->select('year')
        ->distinct()
        ->orderBy('year', 'asc')
        ->pluck('year')
        ->toArray();

    array_unshift($availableYears, 'all');

    $selectedYear = $request->get('year', 'all');

    $user = auth()->user();
    $userRCenter = $user->responsibility_center;
    $userOpDept = $user->operating_department;
    $userRole = $user->role;

    $notifications = DB::table('workplan')
        ->where('user_id', $user->id)
        ->where('status', 'rejected')
        ->select(
            'r_center',
            'strategic_initiatives',
            'comment as remarks',
            'status',
            'form_id'
        )
        ->latest()
        ->get()
        ->unique('form_id')
        ->values();

    if (strtolower($userRole) === 'department manager' && $userOpDept) {

        $workPlansQuery = \App\Models\WorkPlan::where('department', $userOpDept);

        $financialPlansQuery = \App\Models\FinancialPlan::with('workPlan')
            ->where('department', $userOpDept);

        $displayCenter = $userOpDept;

    } elseif ($userRCenter) {

        $workPlansQuery = \App\Models\WorkPlan::where('r_center', $userRCenter);

        $financialPlansQuery = \App\Models\FinancialPlan::with('workPlan')
            ->where('r_center', $userRCenter);

        $displayCenter = $userRCenter;

    } else {

        $workPlansQuery = \App\Models\WorkPlan::query()->whereRaw('1 = 0');

        $financialPlansQuery = \App\Models\FinancialPlan::with('workPlan')
            ->whereRaw('1 = 0');

        $displayCenter = 'N/A';
    }

    if ($selectedYear !== 'all') {
        $workPlansQuery->where('year', $selectedYear);

        $financialPlansQuery->whereHas('workPlan', function ($query) use ($selectedYear) {
            $query->where('year', $selectedYear);
        });
    }

    $workPlans = $workPlansQuery->get();
    $financialPlans = $financialPlansQuery->get();

    $proposedBudget = $financialPlans->reduce(function ($carry, $plan) {
        $rowTotal =
            (float)($plan->q1 ?? 0) +
            (float)($plan->q2 ?? 0) +
            (float)($plan->q3 ?? 0) +
            (float)($plan->q4 ?? 0);

        return $carry + $rowTotal;
    }, 0);

    $approvedBudget = $financialPlans->filter(function ($plan) {
        return strtolower($plan->workPlan->status ?? '') === 'approved';
    })->reduce(function ($carry, $plan) {
        $rowTotal =
            (float)($plan->q1 ?? 0) +
            (float)($plan->q2 ?? 0) +
            (float)($plan->q3 ?? 0) +
            (float)($plan->q4 ?? 0);

        return $carry + $rowTotal;
    }, 0);

    $totalSubmitted = $workPlans->count();

    $stats = [
        'total_submitted' => $totalSubmitted,
        'proposed_budget' => $proposedBudget,
        'approved_budget' => $approvedBudget,
        'r_center' => $displayCenter
    ];

    return view('dashboard', compact(
        'settings',
        'notifications',
        'stats',
        'availableYears',
        'selectedYear'
    ));
}

public function updateStatus(Request $request, $formId)
{
    $request->validate([
        'status' => 'required',
        'comment' => 'nullable|string'
    ]);

    try {
        $updated = \DB::table('workplan')
            ->where('form_id', $formId)
            ->update([
                'status' => $request->status,
                'comment' => $request->comment,
                'updated_at' => now()
            ]);

        if ($updated === 0) {
            return response()->json(['message' => 'No records found for Form ID: ' . $formId], 404);
        }

        return response()->json(['message' => 'Database Updated Successfully']);
        
    } catch (\Exception $e) {
        return response()->json(['message' => $e->getMessage()], 500);
    }
}

public function edit($id)
{
    $user = auth()->user();

    $allowedRoles = ['PREPARER', 'APPROVER', 'MONITOR', 'admin'];
    if (!in_array($user->role, $allowedRoles)) {
        abort(403, 'Unauthorized Access: Your profile tier cannot edit performance plans.');
    }

    $form = \App\Models\Form::findOrFail($id);
    $workPlans = $form->workPlans; 
    $financials = \App\Models\FinancialPlan::whereIn('workplan_id', $workPlans->pluck('id'))->get();

    $dropdownOptions = \App\Models\Dropdown::all()->groupBy('type'); 

    

    return view('plans.edit', compact('form', 'workPlans', 'financials', 'dropdownOptions'));
}

public function getDrafts()
{
    $drafts = Form::where('status', 'draft')
                  ->where('user_id', auth()->id())
                  ->orderBy('updated_at', 'desc')
                  ->get();

    return view('plans.partials.drafts_list', compact('drafts'));
}



public function divisionProfile($r_center)
{
    // Kunin ang lahat ng WorkPlans para sa division na ito
    $workPlans = \App\Models\WorkPlan::where('r_center', $r_center)->get();
    
    // Kunin ang lahat ng FinancialPlans at i-load ang workPlan relationship para sa status check
    $financialPlans = \App\Models\FinancialPlan::with('workPlan')
        ->where('r_center', $r_center)
        ->get();

    // 1. Manual Computation para sa PROPOSED BUDGET (Lahat ng records)
    $proposedBudget = $financialPlans->reduce(function ($carry, $plan) {
        $rowTotal = (float)($plan->q1 ?? 0) + (float)($plan->q2 ?? 0) + (float)($plan->q3 ?? 0) + (float)($plan->q4 ?? 0);
        return $carry + $rowTotal;
    }, 0);

    // 2. Manual Computation para sa APPROVED BUDGET (Approved records only)
    $approvedBudget = $financialPlans->filter(function ($plan) {
        // Chinecheck natin kung 'approved' ang status sa workplans table
        return strtolower($plan->workPlan->status ?? '') === 'approved';
    })->reduce(function ($carry, $plan) {
        $rowTotal = (float)($plan->q1 ?? 0) + (float)($plan->q2 ?? 0) + (float)($plan->q3 ?? 0) + (float)($plan->q4 ?? 0);
        return $carry + $rowTotal;
    }, 0);

    $stats = [
        'total_submitted' => $workPlans->count(),
        'proposed_budget' => $proposedBudget,
        'approved_budget' => $approvedBudget,
    ];

    return view('division.profile', compact('r_center', 'workPlans', 'financialPlans', 'stats'));
}


    public function financeDashboard(Request $request)
    {
        $availableYears = DB::table('workplan')
            ->whereNotNull('year')
            ->select('year')
            ->distinct()
            ->orderBy('year', 'desc')
            ->pluck('year')
            ->toArray();

        array_unshift($availableYears, 'all');

        $selectedYear = $request->get('year', 'all');
        $selectedRC = $request->get('r_center', 'all');
        $selectedDept = $request->get('department', 'all');
        $selectedExpenseClass = $request->get('expense_class', 'all');
        $selectedProgram = $request->get('program', 'all');
        $selectedAccountTitle = $request->get('account_title', 'all');
        $selectedStatus = $request->get('status', 'all');

        $settings = DB::table('settings')->where('id', 1)->first();

        $baseQuery = DB::table('financialplans as fp')
            ->join('workplan as wp', 'fp.workplan_id', '=', 'wp.id');

        if ($selectedYear !== 'all') {
            $baseQuery->where('wp.year', $selectedYear);
        }

        if ($selectedRC !== 'all') {
            $baseQuery->where('fp.r_center', $selectedRC);
        }

        if ($selectedDept !== 'all') {
            $baseQuery->where('fp.department', $selectedDept);
        }

        if ($selectedExpenseClass !== 'all') {
            if ($selectedExpenseClass === 'Unassigned') {
                $baseQuery->where(function ($q) {
                    $q->whereNull('fp.expense_class')
                      ->orWhereRaw("TRIM(fp.expense_class) = ''");
                });
            } else {
                $baseQuery->where('fp.expense_class', $selectedExpenseClass);
            }
        }

        if ($selectedProgram !== 'all') {
            $baseQuery->where('fp.programs', $selectedProgram);
        }

        if ($selectedAccountTitle !== 'all') {
            $baseQuery->where('fp.account_title', $selectedAccountTitle);
        }

        if ($selectedStatus !== 'all') {
            $baseQuery->whereRaw('LOWER(TRIM(wp.status)) = ?', [strtolower($selectedStatus)]);
        }

        $totalExpression = '(COALESCE(fp.q1, 0) + COALESCE(fp.q2, 0) + COALESCE(fp.q3, 0) + COALESCE(fp.q4, 0))';

        $filterQuery = DB::table('financialplans as fp')
            ->join('workplan as wp', 'fp.workplan_id', '=', 'wp.id');

        if ($selectedYear !== 'all') {
            $filterQuery->where('wp.year', $selectedYear);
        }

        $responsibilityCenters = (clone $filterQuery)
            ->whereNotNull('fp.r_center')
            ->whereRaw("TRIM(fp.r_center) <> ''")
            ->distinct()
            ->orderBy('fp.r_center')
            ->pluck('fp.r_center')
            ->values();

        $departments = (clone $filterQuery)
            ->whereNotNull('fp.department')
            ->whereRaw("TRIM(fp.department) <> ''")
            ->distinct()
            ->orderBy('fp.department')
            ->pluck('fp.department')
            ->values();

        $expenseClasses = (clone $filterQuery)
            ->select(DB::raw("COALESCE(NULLIF(TRIM(fp.expense_class), ''), 'Unassigned') as exp_class"))
            ->distinct()
            ->orderBy('exp_class')
            ->pluck('exp_class')
            ->values();

        $programs = (clone $filterQuery)
            ->whereNotNull('fp.programs')
            ->whereRaw("TRIM(fp.programs) <> ''")
            ->distinct()
            ->orderBy('fp.programs')
            ->pluck('fp.programs')
            ->values();

        $accountTitles = (clone $filterQuery)
            ->whereNotNull('fp.account_title')
            ->whereRaw("TRIM(fp.account_title) <> ''")
            ->distinct()
            ->orderBy('fp.account_title')
            ->pluck('fp.account_title')
            ->values();

        $statuses = DB::table('workplan')
            ->whereNotNull('status')
            ->whereRaw("TRIM(status) <> ''")
            ->distinct()
            ->orderBy('status')
            ->pluck('status')
            ->values();

        $globalStats = [
            'total_submissions' => (clone $baseQuery)->distinct('wp.id')->count('wp.id'),
            'proposed_budget'  => (clone $baseQuery)->sum(DB::raw($totalExpression)) ?: 0,
            'approved_budget'  => (clone $baseQuery)->whereRaw("LOWER(TRIM(wp.status)) = 'approved'")->sum(DB::raw($totalExpression)) ?: 0,
            'ps_total'         => (clone $baseQuery)->whereRaw("UPPER(TRIM(fp.expense_class)) = 'PS'")->sum(DB::raw($totalExpression)) ?: 0,
            'mooe_total'       => (clone $baseQuery)->whereRaw("UPPER(TRIM(fp.expense_class)) = 'MOOE'")->sum(DB::raw($totalExpression)) ?: 0,
            'co_total'         => (clone $baseQuery)->whereRaw("UPPER(TRIM(fp.expense_class)) = 'CO'")->sum(DB::raw($totalExpression)) ?: 0,
        ];

        $divisionRows = (clone $baseQuery)
            ->select(
                'fp.r_center',
                DB::raw('COUNT(DISTINCT wp.id) as total_submissions'),
                DB::raw("SUM($totalExpression) as proposed_budget"),
                DB::raw("SUM(CASE WHEN LOWER(TRIM(wp.status)) = 'approved' THEN $totalExpression ELSE 0 END) as approved_budget"),
                DB::raw("SUM(CASE WHEN UPPER(TRIM(fp.expense_class)) = 'PS' THEN $totalExpression ELSE 0 END) as ps_total"),
                DB::raw("SUM(CASE WHEN UPPER(TRIM(fp.expense_class)) = 'MOOE' THEN $totalExpression ELSE 0 END) as mooe_total"),
                DB::raw("SUM(CASE WHEN UPPER(TRIM(fp.expense_class)) = 'CO' THEN $totalExpression ELSE 0 END) as co_total")
            )
            ->groupBy('fp.r_center')
            ->orderBy('fp.r_center')
            ->get();

        $programRows = (clone $baseQuery)
            ->select(
                DB::raw("COALESCE(NULLIF(TRIM(fp.programs), ''), 'Unassigned') as program"),
                DB::raw('COUNT(DISTINCT wp.id) as submissions'),
                DB::raw("SUM(COALESCE(fp.q1,0)) as q1"),
                DB::raw("SUM(COALESCE(fp.q2,0)) as q2"),
                DB::raw("SUM(COALESCE(fp.q3,0)) as q3"),
                DB::raw("SUM(COALESCE(fp.q4,0)) as q4"),
                DB::raw("SUM($totalExpression) as total")
            )
            ->groupBy('program')
            ->orderBy('program')
            ->get();

        $accountRows = (clone $baseQuery)
            ->select(
                DB::raw("COALESCE(NULLIF(TRIM(fp.account_title), ''), 'Unassigned') as account_title"),
                DB::raw("COALESCE(NULLIF(TRIM(fp.expense_class), ''), 'Unassigned') as expense_class"),
                DB::raw('COUNT(DISTINCT wp.id) as submissions'),
                DB::raw("SUM(COALESCE(fp.q1,0)) as q1"),
                DB::raw("SUM(COALESCE(fp.q2,0)) as q2"),
                DB::raw("SUM(COALESCE(fp.q3,0)) as q3"),
                DB::raw("SUM(COALESCE(fp.q4,0)) as q4"),
                DB::raw("SUM($totalExpression) as total")
            )
            ->groupBy('account_title', 'expense_class')
            ->orderBy('account_title')
            ->get();

        return view('dashfinance', compact(
            'settings',
            'availableYears',
            'selectedYear',
            'selectedRC',
            'selectedDept',
            'selectedExpenseClass',
            'selectedProgram',
            'selectedAccountTitle',
            'selectedStatus',
            'responsibilityCenters',
            'departments',
            'expenseClasses',
            'programs',
            'accountTitles',
            'statuses',
            'globalStats',
            'divisionRows',
            'programRows',
            'accountRows'
        ));
    }


public function viewAttachmentWFP(Request $request)
{
    $filePath = $request->query('path'); 

    if (!$filePath) {
        return abort(404, 'File path is missing.');
    }

    $fileName = basename($filePath);

    $baseUrl = 'http://54.255.221.225/ViewattachmentWFP.php';
    
    $queryParams = [
        'key' => $fileName,
    ];
    
    $fullUrl = $baseUrl . '?' . http_build_query($queryParams);
    
    return redirect()->away($fullUrl);
}

public function copySearch()
{
    $currentUserRCenter = auth()->user()->responsibility_center; 

    $forms = Form::with(['workPlans.financialPlans'])
        ->where('created_by', $currentUserRCenter)
        ->where('status', '!=', 'draft')
        ->whereHas('workPlans')
        ->latest()
        ->get();

    return view('plans.copyplan', compact('forms'));
}

public function copyLoad(Request $request, $id)
{
    $form = Form::with(['workPlans.financialPlans'])->findOrFail($id);
    
    $selectedWorkPlanIds = $request->input('selected_work_plans', []);
    if (!empty($selectedWorkPlanIds)) {
        $form->setRelation('workPlans', $form->workPlans->whereIn('id', $selectedWorkPlanIds));
    }

    $dropdownOptions = \DB::table('dropdown_settings')
        ->get()
        ->groupBy('type');

    $targetYear = $request->input('new_year', $form->year); 

    $isCopy = true;

    return view('plans.create', compact('form', 'dropdownOptions', 'isCopy', 'targetYear'));
}

public function batchCopy(Request $request)
{
    $request->validate([
        'form_ids' => ['required', 'array', 'min:1'],
        'form_ids.*' => ['integer'],
        'new_year' => ['required', 'integer', 'digits:4'],
    ]);

    $currentUserRCenter = auth()->user()->responsibility_center;
    $newYear = $request->input('new_year');

    $forms = Form::with(['workPlans.financialPlans'])
        ->whereIn('id', $request->input('form_ids'))
        ->where('created_by', $currentUserRCenter)
        ->where('status', '!=', 'draft')
        ->get();

    if ($forms->count() !== count($request->input('form_ids'))) {
        return back()->with('error', 'One or more selected plans are invalid or unavailable.');
    }

    try {
        DB::transaction(function () use ($forms, $newYear) {

            foreach ($forms as $form) {

                $newForm = $form->replicate();

                $newForm->form_ref = 'REF-' . strtoupper(Str::random(8));
                $newForm->year = $newYear;

                $newForm->save();

                foreach ($form->workPlans as $workPlan) {

                    $newWorkPlan = $workPlan->replicate();

                    $newWorkPlan->form_id = $newForm->id;
                    $newWorkPlan->year = $newYear;

                    $newWorkPlan->save();

                    foreach ($workPlan->financialPlans as $financialPlan) {

                        $newFinancialPlan = $financialPlan->replicate();

                        $newFinancialPlan->form_id = $newForm->id;
                        $newFinancialPlan->workplan_id = $newWorkPlan->id;
                        $newFinancialPlan->year = $newYear;

                        $newFinancialPlan->save();
                    }
                }
            }
        });

    } catch (\Exception $e) {
        return back()->with('error', 'Batch copy failed: ' . $e->getMessage());
    }

    return redirect()->route('plans.copy.search')->with('success', $forms->count() . ' plan copied successfully to year ' . $newYear . '.');
}
}

