<?php

namespace App\Http\Controllers\Api\HR;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EmployeeDocumentController extends Controller
{
    public function __construct(
        protected AuditService $audit
    ) {}

    private function companyId(): string
    {
        $companyIds = auth()->user()
            ->branches()
            ->distinct()
            ->pluck('company_id');

        abort_unless($companyIds->count() === 1, 403);

        return $companyIds->first();
    }

    public function index($employeeId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $documents = $employee->documents()
            ->with('uploader:id,name,email')
            ->latest()
            ->paginate(15);

        return response()->json([
            'message' => 'Employee documents retrieved successfully.',
            'data' => $documents,
        ]);
    }

    public function store(Request $request, $employeeId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $validated = $request->validate([
            'document_type' => ['required', 'string', 'max:100'],
            'document_name' => ['required', 'string', 'max:255'],
            'document_number' => ['nullable', 'string', 'max:100'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        if (
            !empty($validated['issued_on']) &&
            !empty($validated['expires_on']) &&
            Carbon::parse($validated['expires_on'])
                ->lt(Carbon::parse($validated['issued_on']))
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'expires_on' => [
                    'Expiry date must be after or equal to the issue date.',
                ],
            ]);
        }

        $path = $request->file('file')->store(
            'employee-documents/' . $employee->employee_code,
            'local'
        );

        if ($path === false) {
            abort(500, 'Unable to store employee document.');
        }

        try {
            $document = DB::transaction(function () use (
                $employee,
                $validated,
                $request,
                $path,
                $companyId
            ) {
                $document = $employee->documents()->create([
                    'document_type' => $validated['document_type'],
                    'document_name' => $validated['document_name'],
                    'document_number' => $validated['document_number'] ?? null,
                    'file_path' => $path,
                    'file_name' => $request->file('file')->getClientOriginalName(),
                    'mime_type' => $request->file('file')->getMimeType(),
                    'file_size' => $request->file('file')->getSize(),
                    'issued_on' => $validated['issued_on'] ?? null,
                    'expires_on' => $validated['expires_on'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'uploaded_by' => auth()->id(),
                ]);

                $this->audit->log(
                    $document,
                    'created',
                    [],
                    $document->toArray(),
                    'Employee document uploaded.',
                    ['employee_id' => $employee->id],
                    auth()->user(),
                    $companyId,
                    null
                );

                return $document;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return response()->json([
            'message' => 'Employee document uploaded successfully.',
            'data' => $document->load('uploader:id,name,email'),
        ], 201);
    }

    public function show($employeeId, $documentId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $document = $employee->documents()
            ->with('uploader:id,name,email')
            ->findOrFail($documentId);

        return response()->json([
            'message' => 'Employee document retrieved successfully.',
            'data' => $document,
        ]);
    }

    public function download($employeeId, $documentId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $document = $employee->documents()
            ->findOrFail($documentId);

        $disk = Storage::disk('local');

        if (!$disk->exists($document->file_path)) {
            abort(404, 'Document file not found.');
        }

        $stream = $disk->readStream($document->file_path);

        if (!is_resource($stream)) {
            abort(404, 'Unable to read document file.');
        }

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, $document->file_name ?? basename($document->file_path), [
            'Content-Type' => $document->mime_type ?? 'application/octet-stream',
        ]);
    }

    public function update(Request $request, $employeeId, $documentId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $document = $employee->documents()
            ->findOrFail($documentId);

        $validated = $request->validate([
            'document_type' => ['sometimes', 'required', 'string', 'max:100'],
            'document_name' => ['sometimes', 'required', 'string', 'max:255'],
            'document_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'file' => ['sometimes', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'issued_on' => ['sometimes', 'nullable', 'date'],
            'expires_on' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $effectiveIssuedOn = array_key_exists('issued_on', $validated)
            ? $validated['issued_on']
            : $document->issued_on?->toDateString();

        $effectiveExpiresOn = array_key_exists('expires_on', $validated)
            ? $validated['expires_on']
            : $document->expires_on?->toDateString();

        if (
            $effectiveIssuedOn !== null &&
            $effectiveExpiresOn !== null &&
            Carbon::parse($effectiveExpiresOn)
                ->lt(Carbon::parse($effectiveIssuedOn))
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'expires_on' => [
                    'Expiry date must be after or equal to the issue date.',
                ],
            ]);
        }

        $oldPath = $document->file_path;
        $newPath = null;

        if ($request->hasFile('file')) {
            $newPath = $request->file('file')->store(
                'employee-documents/' . $employee->employee_code,
                'local'
            );

            if ($newPath === false) {
                abort(500, 'Unable to store replacement document.');
            }
        }

        try {
            DB::transaction(function () use (
                $document,
                $validated,
                $request,
                $newPath,
                $companyId
            ) {
                $oldValues = $document->only([
                    'document_type',
                    'document_name',
                    'document_number',
                    'file_path',
                    'file_name',
                    'mime_type',
                    'file_size',
                    'issued_on',
                    'expires_on',
                    'notes',
                ]);

                $oldValues = (array) $oldValues;

                $updateData = collect($validated)
                    ->except('file')
                    ->all();

                if ($newPath !== null) {
                    $file = $request->file('file');

                    $updateData = array_merge($updateData, [
                        'file_path' => $newPath,
                        'file_name' => $file->getClientOriginalName(),
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                    ]);
                }

                $document->update($updateData);

                $newValues = (array) $document->fresh()->only([
                    'document_type',
                    'document_name',
                    'document_number',
                    'file_path',
                    'file_name',
                    'mime_type',
                    'file_size',
                    'issued_on',
                    'expires_on',
                    'notes',
                ]);

                $this->audit->log(
                    $document,
                    'updated',
                    $oldValues,
                    $newValues,
                    'Employee document updated.',
                    ['employee_id' => $document->employee_id],
                    auth()->user(),
                    $companyId,
                    null
                );
            });
        } catch (\Throwable $e) {
            if ($newPath !== null) {
                Storage::disk('local')->delete($newPath);
            }

            throw $e;
        }

        if ($newPath !== null) {
            Storage::disk('local')->delete($oldPath);
        }

        return response()->json([
            'message' => 'Employee document updated successfully.',
            'data' => $document->fresh()->load('uploader:id,name,email'),
        ]);
    }

    public function destroy($employeeId, $documentId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)->findOrFail($employeeId);

        $document = $employee->documents()->findOrFail($documentId);

        DB::transaction(function () use (
            $document,
            $companyId
        ) {
            $oldValues = (array) $document->only([
                'document_type',
                'document_name',
                'document_number',
                'file_path',
                'file_name',
                'mime_type',
                'file_size',
                'issued_on',
                'expires_on',
                'notes',
            ]);

            $document->delete();

            $newValues = array_merge($oldValues, [
                'deleted_at' => $document->deleted_at?->toDateTimeString(),
            ]);

            $this->audit->log(
                $document,
                'deleted',
                $oldValues,
                $newValues,
                'Employee document moved to trash.',
                ['employee_id' => $document->employee_id],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Employee document deleted successfully.',
        ]);
    }

    public function restore($employeeId, $documentId)
    {
        $companyId = $this->companyId();

        $employee = Employee::where('company_id', $companyId)
            ->findOrFail($employeeId);

        $document = $employee->documents()
            ->onlyTrashed()
            ->findOrFail($documentId);

        DB::transaction(function () use ($document, $companyId) {

            $oldValues = [
                'deleted_at' => $document->deleted_at?->toDateTimeString(),
            ];

            $document->restore();

            $newValues = [
                'deleted_at' => null,
            ];

            $this->audit->log(
                $document,
                'restored',
                $oldValues,
                $newValues,
                'Employee document restored.',
                ['employee_id' => $document->employee_id],
                auth()->user(),
                $companyId,
                null
            );
        });

        return response()->json([
            'message' => 'Employee document restored successfully.',
            'data' => $document->fresh()->load('uploader:id,name,email'),
        ]);
    }
}