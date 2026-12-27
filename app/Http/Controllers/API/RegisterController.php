<?php

namespace App\Http\Controllers\API;

use App\Exceptions\Api\BadRequestException;
use App\Exceptions\Api\FileUploadException;
use App\Exceptions\Api\ForbiddenException;
use App\Exceptions\Api\ResourceNotFoundException;
use App\Exceptions\Api\UnauthorizedException;
use App\Http\Controllers\API\Traits\HasMediaUpload;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\ApproveNooRequest;
use App\Http\Requests\API\ConfirmNooRequest;
use App\Http\Requests\API\RejectNooRequest;
use App\Http\Requests\API\SubmitLeadRequest;
use App\Http\Requests\API\SubmitNooRequest;
use App\Http\Requests\API\UpgradeLeadRequest;
use App\Http\Resources\Register\RegisterCompactResource;
use App\Http\Resources\Register\RegisterResource;
use App\Jobs\SendNotificationJob;
use App\Jobs\SendRegisterCreatedNotificationJob;
use App\Models\BadanUsaha;
use App\Models\Cluster;
use App\Models\Division;
use App\Models\Region;
use App\Models\Register;
use App\Models\User;
use App\Rules\VideoMimeOrSignature;
use App\Services\FileUploadService;
use App\Services\OutletRequests\OutletRequestEngine;
use App\Services\RegisterAttributeService;
use App\Services\Registers\ReplacedRegistrations;
use App\Support\OrganizationalName;
use App\Support\StorageDisk;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class RegisterController extends Controller
{
    use HasMediaUpload;

    public function __construct(
        protected FileUploadService $fileUpload,
        protected OutletRequestEngine $outletRequests,
        protected RegisterAttributeService $registerAttributes,
        protected ReplacedRegistrations $replacedRegistrations,
    ) {}

    public function submitLead(SubmitLeadRequest $request)
    {
        $message = 'berhasil menambahkan LEAD '.$request->nama_outlet;

        if ($this->isResend($request)) {
            return $this->saved($message);
        }

        $temporaryFiles = [];
        $mediaQueue = [];
        $mediaDispatched = false;
        $attributeUploads = [];

        try {
            $user = Auth::user();
            $hierarchy = $this->resolveHierarchy($user, $request);

            if ($this->isHierarchyIncomplete($hierarchy)) {
                throw new BadRequestException('Organizational hierarchy is required', [
                    'badanusaha_id' => $hierarchy['badanusaha_id'] ? null : ['Required'],
                    'divisi_id' => $hierarchy['divisi_id'] ? null : ['Required'],
                    'region_id' => $hierarchy['region_id'] ? null : ['Required'],
                    'cluster_id' => $hierarchy['cluster_id'] ? null : ['Required'],
                ]);
            }

            // Log Lead store initiated
            Log::channel('lead')->info('Penyimpanan lead dimulai', [
                'user_id' => $user->id,
                'role_id' => $user->role_id,
                'nama_outlet' => $request->nama_outlet,
                'has_video' => $request->hasFile('video'),
            ]);

            $customAttributes = $this->registerAttributes->collectFromRequest(
                $request,
                $this->registerAttributes->resolveForIds(
                    (int) $hierarchy['badanusaha_id'],
                    (int) $hierarchy['divisi_id'],
                    (int) $hierarchy['region_id'],
                    (int) $hierarchy['cluster_id'],
                    'LEAD',
                ),
                'LEAD',
                $attributeUploads,
            );

            $data = [
                'nama_outlet' => $request->nama_outlet,
                'alamat_outlet' => $request->alamat_outlet,
                'nama_pemilik_outlet' => $request->nama_pemilik,
                'nomer_tlp_outlet' => $request->nomer_pemilik,
                'nomer_wakil_outlet' => $request->nomer_perwakilan,
                'ktp_outlet' => '-',
                'distric' => $request->distric,
                'oppo' => $request->oppo,
                'vivo' => $request->vivo,
                'samsung' => $request->samsung,
                'xiaomi' => $request->xiaomi,
                'realme' => $request->realme,
                'fl' => $request->fl,
                'latlong' => $request->latlong,
                'created_by_id' => $user->id,
                'client_request_id' => $request->input('client_request_id'),
                'tm_id' => $hierarchy['tm_id'],
                'type' => 'LEAD',
                'poto_ktp' => '-',
                'badanusaha_id' => $hierarchy['badanusaha_id'],
                'divisi_id' => $hierarchy['divisi_id'],
                'region_id' => $hierarchy['region_id'],
                'cluster_id' => $hierarchy['cluster_id'],
                'custom_attributes' => $customAttributes,
                'video' => $request->input('video', '-'),
            ];

            $rules = [];
            for ($i = 0; $i <= 3; $i++) {
                if ($request->hasFile('photo'.$i)) {
                    $rules['photo'.$i] = ['file', 'image', 'mimes:jpg,jpeg,png', 'max:10240'];
                }
            }
            if ($request->hasFile('video')) {
                $rules['video'] = ['file', new VideoMimeOrSignature, 'max:51200'];
            }
            if (! empty($rules)) {
                $request->validate($rules);
            }

            for ($i = 0; $i <= 3; $i++) {
                $file = $request->file('photo'.$i);
                if (! $file) {
                    continue;
                }

                $original = $file->getClientOriginalName();
                if (Str::contains($original, 'fotodepan')) {
                    $target = 'poto_depan';
                } elseif (Str::contains($original, 'fotokanan')) {
                    $target = 'poto_kanan';
                } elseif (Str::contains($original, 'fotokiri')) {
                    $target = 'poto_kiri';
                } else {
                    $target = 'poto_shop_sign';
                }

                $temporaryPath = $this->fileUpload->storeTemporary($file, 'tmp');

                $temporaryFiles[] = $temporaryPath;
                $data[$target] = $temporaryPath;

                // Map target to file type for optimized processing
                $fileType = $this->mapTargetToFileType($target);

                $mediaQueue[] = [
                    'field' => $target,
                    'tmp_path' => $temporaryPath,
                    'type' => $fileType, // Use type instead of directory - TRUE FLAT STORAGE!
                ];
            }

            if ($request->hasFile('video')) {
                $video = $request->file('video');
                $temporaryPath = $this->fileUpload->storeTemporary($video, 'tmp');

                Log::channel('lead')->info('Video lead diantrekan untuk penyimpanan', [
                    'user_id' => $user->id,
                    'original_name' => $video->getClientOriginalName(),
                ]);

                $temporaryFiles[] = $temporaryPath;
                $data['video'] = $temporaryPath;
                $mediaQueue[] = [
                    'field' => 'video',
                    'tmp_path' => $temporaryPath,
                    'type' => 'register-video',
                ];
            }

            $register = $this->store($request, $data);

            // Process media files using unified trait
            $mediaDispatched = $this->dispatchMediaJob('register', $register->id, $mediaQueue);

            // Log Lead store completed
            Log::channel('lead')->info('Penyimpanan lead selesai', [
                'lead_id' => $register->id,
                'outlet_code' => 'LEAD'.$register->id,
            ]);

            return $this->saved($message);
        } catch (RuntimeException $e) {
            $this->cleanupTemporaryFiles($temporaryFiles);
            $this->cleanupAttributeUploads($attributeUploads, $register ?? null);

            // The first send was stored while this one was being handled.
            if ($e instanceof UniqueConstraintViolationException && $this->isResend($request)) {
                return $this->saved($message);
            }

            throw new FileUploadException($e->getMessage());
        } catch (Exception $e) {
            if (! $mediaDispatched) {
                $this->cleanupTemporaryFiles($temporaryFiles);
            }
            $this->cleanupAttributeUploads($attributeUploads, $register ?? null);

            Log::channel('lead')->error('Penyimpanan lead gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function upgradeLead(UpgradeLeadRequest $request)
    {
        $message = 'berhasil menambahkan Lead '.$request->nama_outlet;
        $attributeUploads = [];
        $upgraded = false;

        try {
            $lead = Register::visibleTo(Auth::user())->findOrFail($request->id);

            // Validate that register is a LEAD before allowing upgrade
            if (strtoupper((string) $lead->type) !== 'LEAD') {
                // The same KTP again: the upgrade was stored, but its answer never reached the app.
                if ($lead->ktp_outlet === $request->noktp) {
                    return $this->saved($message);
                }

                throw new BadRequestException('Register bukan LEAD');
            }

            // A NOO needs its NOO attributes: values filled in as a LEAD are
            // kept and count as filled, the rest must come with the upgrade.
            $customAttributes = $this->registerAttributes->collectFromRequest(
                $request,
                $this->registerAttributes->resolveForIds(
                    $lead->badanusaha_id ? (int) $lead->badanusaha_id : null,
                    $lead->divisi_id ? (int) $lead->divisi_id : null,
                    $lead->region_id ? (int) $lead->region_id : null,
                    $lead->cluster_id ? (int) $lead->cluster_id : null,
                    'NOO',
                ),
                'NOO',
                $attributeUploads,
                $lead->custom_attributes,
            );

            $file = $request->file('photo');

            $path = $this->fileUpload->uploadImageOptimized($file, 'register-ktp');
            $lead['poto_ktp'] = $path;
            if ($request->hasFile('video')) {
                $lead['video'] = $attributeUploads[] = $this->fileUpload->uploadVideoOptimized($request->file('video'), 'register-video');
            }
            $lead['ktp_outlet'] = $request->noktp;
            $lead['type'] = 'NOO';
            $previousAttributeImages = $this->registerAttributes->imagePaths($lead->custom_attributes);
            $lead['custom_attributes'] = $customAttributes;
            $upgraded = DB::transaction(fn (): bool => $lead->update());

            // Images replaced during the upgrade are no longer referenced.
            if ($upgraded) {
                foreach (array_diff($previousAttributeImages, $this->registerAttributes->imagePaths($customAttributes)) as $replacedPath) {
                    StorageDisk::delete($replacedPath, $this->fileUpload->disk());
                }
            }

            $recipientIds = $this->buildNotificationRecipients(Auth::user(), [
                'badanusaha_id' => $lead->badanusaha_id,
                'divisi_id' => $lead->divisi_id,
                'region_id' => $lead->region_id,
                'cluster_id' => $lead->cluster_id,
                'tm_id' => $lead->tm_id ?? Auth::user()->tm?->id ?? Auth::user()->id,
            ]);

            $this->dispatchNotification(
                'Register baru '.$lead->nama_outlet.' ditambahkan oleh '.Auth::user()->nama_lengkap,
                $recipientIds
            );

            return $this->saved($message);
        } catch (RuntimeException $e) {
            $this->cleanupUpgradeAttributeUploads($attributeUploads, $upgraded);
            throw new FileUploadException($e->getMessage());
        } catch (Exception $e) {
            $this->cleanupUpgradeAttributeUploads($attributeUploads, $upgraded);
            Log::channel('lead')->error('Upgrade lead gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function fetch(Request $request)
    {
        try {
            $user = Auth::user();
            $request->validate([
                'compact' => 'sometimes|boolean',
                'per_page' => 'sometimes|integer|min:1|max:100',
            ]);
            $compact = $request->boolean('compact', true);

            // Eager load relationships untuk menghindari N+1
            $query = Register::with($compact ? [
                'badanusaha:id,name',
                'cluster:id,name',
                'region:id,name',
                'divisi:id,name',
                'createdBy:id,nama_lengkap',
                'confirmedBy:id,nama_lengkap',
                'approvedBy:id,nama_lengkap',
                'rejectedBy:id,nama_lengkap',
            ] : [
                'badanusaha',
                'cluster',
                'region',
                'divisi',
                'createdBy',
                'confirmedBy',
                'approvedBy',
                'rejectedBy',
            ]);

            if ($compact) {
                $query->select([
                    'id',
                    'kode_outlet',
                    'nama_outlet',
                    'alamat_outlet',
                    'status',
                    'type',
                    'keterangan',
                    'distric',
                    'latlong',
                    'badanusaha_id',
                    'divisi_id',
                    'region_id',
                    'cluster_id',
                    'created_at',
                ]);
            }

            $perPage = $request->filled('per_page')
                ? min((int) $request->input('per_page'), 100)
                : null;
            $query->visibleTo($user)->latest();

            // Determine resource class based on compact mode
            $resourceClass = $compact ? RegisterCompactResource::class : RegisterResource::class;

            if ($perPage) {
                $registers = $query->paginate($perPage);

                return $resourceClass::collection($registers)->additional([
                    'meta' => [
                        'code' => 200,
                        'status' => 'success',
                        'message' => 'fetch register success',
                        'pagination' => [
                            'current_page' => $registers->currentPage(),
                            'per_page' => $registers->perPage(),
                            'total' => $registers->total(),
                            'last_page' => $registers->lastPage(),
                            'has_more_pages' => $registers->hasMorePages(),
                        ],
                    ],
                    'errors' => null,
                ]);
            }

            $registers = $query->get();

            return $resourceClass::collection($registers)->additional([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'fetch register success',
                ],
                'errors' => null,
            ]);
        } catch (Exception $e) {
            Log::channel('noo')->error('Pengambilan register gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Get register counts by status for current user
     */
    public function count(Request $request)
    {
        $user = Auth::user();

        $query = Register::visibleTo($user);

        $countRow = $query
            ->selectRaw("SUM(CASE WHEN type = 'LEAD' THEN 1 ELSE 0 END) as lead")
            ->selectRaw("SUM(CASE WHEN type = 'NOO' AND status = 'PENDING' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status = 'CONFIRMED' THEN 1 ELSE 0 END) as confirmed")
            ->selectRaw("SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) as approved")
            ->selectRaw("SUM(CASE WHEN status = 'REJECTED' THEN 1 ELSE 0 END) as rejected")
            ->selectRaw('COUNT(*) as total')
            ->first();

        $counts = [
            'lead' => (int) ($countRow->lead ?? 0),
            'pending' => (int) ($countRow->pending ?? 0),
            'confirmed' => (int) ($countRow->confirmed ?? 0),
            'approved' => (int) ($countRow->approved ?? 0),
            'rejected' => (int) ($countRow->rejected ?? 0),
            'total' => (int) ($countRow->total ?? 0),
        ];

        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'berhasil',
            ],
            'data' => $counts,
            'errors' => null,
        ]);
    }

    public function all(Request $request)
    {
        try {
            $user = Auth::user();
            $request->validate([
                'compact' => 'sometimes|boolean',
                'search' => 'sometimes|string',
                'status' => 'sometimes|string|in:lead,pending,confirmed,approved,rejected',
                'per_page' => 'sometimes|integer|min:1|max:100',
            ]);
            $compact = $request->boolean('compact', true);

            // CRITICAL: Block access if user or role is null
            if (! $user || ! $user->role) {
                throw new UnauthorizedException;
            }

            $scopeLevel = $user->role->organizational_scope_level;

            // CRITICAL: Block access if scope level is null
            if (! $scopeLevel) {
                throw new UnauthorizedException;
            }

            // If role has 'all' access, return all registers
            $relations = $compact ? [
                'badanusaha:id,name',
                'cluster:id,name',
                'region:id,name',
                'divisi:id,name',
                'createdBy:id,nama_lengkap',
                'confirmedBy:id,nama_lengkap',
                'approvedBy:id,nama_lengkap',
                'rejectedBy:id,nama_lengkap',
            ] : [
                'badanusaha',
                'cluster',
                'region',
                'divisi',
                'createdBy',
                'confirmedBy',
                'approvedBy',
                'rejectedBy',
            ];

            $selectColumns = $compact ? [
                'id',
                'kode_outlet',
                'nama_outlet',
                'alamat_outlet',
                'status',
                'type',
                'keterangan',
                'distric',
                'latlong',
                'badanusaha_id',
                'divisi_id',
                'region_id',
                'cluster_id',
                'created_at',
            ] : ['*'];

            $query = Register::with($relations);
            if ($compact) {
                $query->select($selectColumns);
            }

            // Apply organizational scope filtering
            $query = $query->visibleTo($user);

            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where(function ($builder) use ($search): void {
                    $builder
                        ->where('nama_outlet', 'like', "%{$search}%")
                        ->orWhere('kode_outlet', 'like', "%{$search}%")
                        ->orWhere('distric', 'like', "%{$search}%");
                });
            }

            $status = (string) $request->input('status', '');
            if ($status !== '') {
                switch ($status) {
                    case 'lead':
                        $query->where('type', 'LEAD');
                        break;
                    case 'pending':
                        $query->where('type', 'NOO')->where('status', 'PENDING');
                        break;
                    case 'confirmed':
                        $query->where('status', 'CONFIRMED');
                        break;
                    case 'approved':
                        $query->where('status', 'APPROVED');
                        break;
                    case 'rejected':
                        $query->where('status', 'REJECTED');
                        break;
                }
            }

            $perPage = $request->filled('per_page')
                ? min((int) $request->input('per_page'), 100)
                : null;
            $query = $query->latest();

            // Determine resource class based on compact mode
            $resourceClass = $compact ? RegisterCompactResource::class : RegisterResource::class;

            if ($perPage) {
                $registers = $query->paginate($perPage);

                return $resourceClass::collection($registers)->additional([
                    'meta' => [
                        'code' => 200,
                        'status' => 'success',
                        'message' => 'fetch register success',
                        'pagination' => [
                            'current_page' => $registers->currentPage(),
                            'per_page' => $registers->perPage(),
                            'total' => $registers->total(),
                            'last_page' => $registers->lastPage(),
                            'has_more_pages' => $registers->hasMorePages(),
                        ],
                    ],
                    'errors' => null,
                ]);
            }

            $registers = $query->get();

            return $resourceClass::collection($registers)->additional([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'fetch register success',
                ],
                'errors' => null,
            ]);
        } catch (Exception $e) {
            Log::channel('noo')->error('Pengambilan semua register gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function submitNoo(SubmitNooRequest $request)
    {
        $message = 'berhasil menambahkan register '.$request->nama_outlet;

        if ($this->isResend($request)) {
            return $this->saved($message);
        }

        $temporaryFiles = [];
        $mediaQueue = [];
        $mediaDispatched = false;
        $attributeUploads = [];

        try {
            $user = Auth::user();
            $hierarchy = $this->resolveHierarchy($user, $request);

            if ($this->isHierarchyIncomplete($hierarchy)) {
                throw new BadRequestException('Organizational hierarchy is required', [
                    'badanusaha_id' => $hierarchy['badanusaha_id'] ? null : ['Required'],
                    'divisi_id' => $hierarchy['divisi_id'] ? null : ['Required'],
                    'region_id' => $hierarchy['region_id'] ? null : ['Required'],
                    'cluster_id' => $hierarchy['cluster_id'] ? null : ['Required'],
                ]);
            }

            // Log NOO store initiated
            Log::channel('noo')->info('Penyimpanan NOO dimulai', [
                'user_id' => $user->id,
                'role_id' => $user->role_id,
                'nama_outlet' => $request->nama_outlet,
                'has_video' => $request->hasFile('video'),
            ]);

            $customAttributes = $this->registerAttributes->collectFromRequest(
                $request,
                $this->registerAttributes->resolveForIds(
                    (int) $hierarchy['badanusaha_id'],
                    (int) $hierarchy['divisi_id'],
                    (int) $hierarchy['region_id'],
                    (int) $hierarchy['cluster_id'],
                    'NOO',
                ),
                'NOO',
                $attributeUploads,
            );

            $data = [
                'nama_outlet' => $request->nama_outlet,
                'alamat_outlet' => $request->alamat_outlet,
                'nama_pemilik_outlet' => $request->nama_pemilik,
                'nomer_tlp_outlet' => $request->nomer_pemilik,
                'nomer_wakil_outlet' => $request->nomer_perwakilan,
                'ktp_outlet' => $request->ktpnpwp,
                'distric' => $request->distric,
                'oppo' => $request->oppo,
                'vivo' => $request->vivo,
                'samsung' => $request->samsung,
                'xiaomi' => $request->xiaomi,
                'realme' => $request->realme,
                'fl' => $request->fl,
                'latlong' => $request->latlong,
                'created_by_id' => $user->id,
                'client_request_id' => $request->input('client_request_id'),
                'tm_id' => $hierarchy['tm_id'],
                'type' => 'NOO',
                'badanusaha_id' => $hierarchy['badanusaha_id'],
                'divisi_id' => $hierarchy['divisi_id'],
                'region_id' => $hierarchy['region_id'],
                'cluster_id' => $hierarchy['cluster_id'],
                'custom_attributes' => $customAttributes,
                'video' => $request->input('video', '-'),
            ];

            // Queue photo uploads for background processing
            for ($i = 0; $i <= 4; $i++) {
                $file = $request->file('photo'.$i);
                if (! $file) {
                    continue;
                }

                $original = $file->getClientOriginalName();
                if (Str::contains($original, 'fotodepan')) {
                    $target = 'poto_depan';
                } elseif (Str::contains($original, 'fotokanan')) {
                    $target = 'poto_kanan';
                } elseif (Str::contains($original, 'fotokiri')) {
                    $target = 'poto_kiri';
                } elseif (Str::contains($original, 'fotoktp')) {
                    $target = 'poto_ktp';
                } else {
                    $target = 'poto_shop_sign';
                }

                $temporaryPath = $this->fileUpload->storeTemporary($file, 'tmp');
                $temporaryFiles[] = $temporaryPath;

                $fileType = $this->mapTargetToFileType($target);

                $mediaQueue[] = [
                    'field' => $target,
                    'tmp_path' => $temporaryPath,
                    'type' => $fileType,
                ];
                $data[$target] = $temporaryPath;
            }

            // Queue video upload for background processing
            if ($request->hasFile('video')) {
                $video = $request->file('video');
                $temporaryPath = $this->fileUpload->storeTemporary($video, 'tmp');

                Log::channel('noo')->info('Video NOO diantrekan untuk penyimpanan', [
                    'user_id' => $user->id,
                    'original_name' => $video->getClientOriginalName(),
                ]);

                $temporaryFiles[] = $temporaryPath;
                $mediaQueue[] = [
                    'field' => 'video',
                    'tmp_path' => $temporaryPath,
                    'type' => 'register-video',
                ];
                $data['video'] = $temporaryPath;
            } else {
                // Log missing video file (as seen in production logs)
                Log::channel('noo')->warning('File video NOO hilang', [
                    'user_id' => $user->id,
                    'payload_outlet' => $request->nama_outlet,
                ]);
            }

            $register = $this->store($request, $data);

            if ($register) {
                SendRegisterCreatedNotificationJob::dispatch($register->id, $user->id, $hierarchy);
            }

            // Process media files using unified trait
            if ($register && $mediaQueue !== []) {
                $mediaDispatched = $this->dispatchMediaJob('register', $register->id, $mediaQueue);
            }

            // Log NOO store completed
            Log::channel('noo')->info('Penyimpanan NOO selesai', [
                'noo_id' => $register->id,
                'outlet_name' => $register->nama_outlet,
            ]);

            return $this->saved($message);
        } catch (RuntimeException $e) {
            $this->cleanupTemporaryFiles($temporaryFiles);
            $this->cleanupAttributeUploads($attributeUploads, $register ?? null);

            // The first send was stored while this one was being handled.
            if ($e instanceof UniqueConstraintViolationException && $this->isResend($request)) {
                return $this->saved($message);
            }

            throw new FileUploadException($e->getMessage());
        } catch (Exception $e) {
            if (! $mediaDispatched) {
                $this->cleanupTemporaryFiles($temporaryFiles);
            }
            $this->cleanupAttributeUploads($attributeUploads, $register ?? null);

            Log::channel('noo')->error('Penyimpanan NOO gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function confirmNoo(ConfirmNooRequest $request)
    {
        try {
            $register = Register::query()->findOrFail($request->id);

            // Only NOO can be confirmed.
            if (strtoupper((string) $register->type) !== 'NOO') {
                throw new BadRequestException('Register bukan NOO');
            }

            // Validate that register.status is PENDING before allowing confirmation.
            if ($register->status !== 'PENDING') {
                throw new BadRequestException('Register sudah diproses sebelumnya');
            }

            $outletRequest = $this->outletRequests->nooRequestFor($register)
                ?? throw new BadRequestException('Register sudah diproses sebelumnya');

            $this->outletRequests->setCommercialTerms(
                $outletRequest,
                Auth::user(),
                (string) $request->kode_outlet,
                (int) $request->limit,
                approveIfNotFinal: $request->status === 'CONFIRMED',
            );
            $register->refresh();
            $recipients = array_filter([
                optional($register->createdBy)->id_notif,
                optional($register->tm)->id_notif,
            ]);

            $this->dispatchNotification(
                'Register '.$register->nama_outlet.' sudah dikonfirmasi oleh '.
                Auth::user()->nama_lengkap,
                $recipients
            );

            return response()->json([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'berhasil update',
                ],
                'data' => $register,
                'errors' => null,
            ]);
        } catch (Exception $e) {
            Log::channel('noo')->error('Konfirmasi NOO gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Removes custom attribute images uploaded for a register that was not saved.
     *
     * @param  list<string>  $paths
     */
    private function cleanupAttributeUploads(array $paths, ?Register $register): void
    {
        if ($paths === [] || $register?->exists) {
            return;
        }

        foreach ($paths as $path) {
            StorageDisk::delete($path, $this->fileUpload->disk());
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function cleanupUpgradeAttributeUploads(array $paths, bool $upgraded): void
    {
        if ($upgraded) {
            return;
        }

        foreach ($paths as $path) {
            StorageDisk::delete($path, $this->fileUpload->disk());
        }
    }

    /** @param  array<string, mixed>  $data */
    private function store(SubmitLeadRequest|SubmitNooRequest $request, array $data): Register
    {
        return DB::transaction(function () use ($request, $data): Register {
            $this->replacedRegistrations->withdraw($request->user(), $request->validated('replaces_request_ids', []));

            return Register::create($data);
        });
    }

    /** Whether this registration was stored already and is sent again because its answer got lost. */
    private function isResend(SubmitLeadRequest|SubmitNooRequest $request): bool
    {
        return $request->filled('client_request_id') && Register::withTrashed()
            ->where('created_by_id', $request->user()->id)
            ->where('client_request_id', $request->input('client_request_id'))
            ->exists();
    }

    private function saved(string $message): JsonResponse
    {
        return response()->json([
            'meta' => ['code' => 200, 'status' => 'success', 'message' => $message],
            'data' => null,
            'errors' => null,
        ]);
    }

    private function cleanupTemporaryFiles(array $paths): void
    {
        if ($paths === []) {
            return;
        }

        $disk = Storage::disk($this->fileUpload->temporaryDisk());

        foreach ($paths as $path) {
            if (! $path) {
                continue;
            }

            $disk->delete($path);
        }
    }

    public function approveNoo(ApproveNooRequest $request)
    {
        try {
            $register = Register::query()->findOrFail($request->id);

            // Only NOO can be approved.
            if (strtoupper((string) $register->type) !== 'NOO') {
                throw new BadRequestException('Register bukan NOO');
            }

            // Validate that register.status is 'CONFIRMED' before allowing approval.
            if ($register->status !== 'CONFIRMED') {
                throw new BadRequestException('Register belum dikonfirmasi');
            }

            $outletRequest = $this->outletRequests->nooRequestFor($register)
                ?? throw new BadRequestException('Register sudah diproses sebelumnya');

            $outletRequest = $this->outletRequests->decide($outletRequest, Auth::user(), ['action' => 'APPROVE']);
            $register->refresh();
            $result = $outletRequest->result ?? [];

            return response()->json([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'berhasil update',
                    'outlet_id' => $result['outlet_id'] ?? null,
                    'duplicate_resolution' => null,
                    'final_kode_outlet' => $result['kode_outlet'] ?? null,
                    'archive_id' => null,
                    'outlet_request_id' => $outletRequest->id,
                    'outlet_request_status' => $outletRequest->status->value,
                ],
                'data' => $register,
                'errors' => null,
            ]);
        } catch (Exception $e) {
            Log::channel('noo')->error('Persetujuan NOO gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function rejectNoo(RejectNooRequest $request)
    {
        try {
            $register = Register::query()->findOrFail($request->id);

            // Only NOO can be rejected.
            if (strtoupper((string) $register->type) !== 'NOO') {
                throw new BadRequestException('Register bukan NOO');
            }

            // Already APPROVED or REJECTED registers cannot be rejected again.
            if ($register->status === 'APPROVED' || $register->status === 'REJECTED') {
                throw new BadRequestException('Register sudah diproses sebelumnya');
            }

            $outletRequest = $this->outletRequests->nooRequestFor($register)
                ?? throw new BadRequestException('Register sudah diproses sebelumnya');

            $this->outletRequests->decide($outletRequest, Auth::user(), ['action' => 'REJECT', 'reason' => $request->alasan]);
            $register->refresh();

            // The requester hears it from the outlet request. They can be the TM here: their own, or for a lost creator.
            $recipient = (int) $register->tm_id === (int) $outletRequest->requested_by_id ? null : $register->tm?->id_notif;
            $this->dispatchNotification(
                'Register '.$register->nama_outlet.' ditolak oleh '.Auth::user()->nama_lengkap.PHP_EOL.'Alasan : '.$request->alasan,
                $recipient ? [$recipient] : []
            );

            return response()->json([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'berhasil update',
                ],
                'data' => $register,
                'errors' => null,
            ]);
        } catch (Exception $e) {
            Log::channel('noo')->error('Penolakan NOO gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function getRegisterOutlet(Request $request)
    {
        try {
            $user = Auth::user();
            $request->validate([
                'compact' => 'sometimes|boolean',
                'per_page' => 'sometimes|integer|min:1|max:100',
            ]);
            $compact = $request->boolean('compact', true);
            $relations = $compact ? [
                'badanusaha:id,name',
                'cluster:id,name',
                'region:id,name',
                'divisi:id,name',
            ] : [
                'badanusaha',
                'cluster',
                'region',
                'divisi',
            ];

            $selectColumns = $compact ? [
                'id',
                'kode_outlet',
                'nama_outlet',
                'alamat_outlet',
                'status',
                'type',
                'keterangan',
                'distric',
                'latlong',
                'badanusaha_id',
                'divisi_id',
                'region_id',
                'cluster_id',
                'created_at',
            ] : ['*'];

            $query = Register::with($relations)
                ->whereNull('approved_by_id')
                ->whereNull('matched_outlet_id')
                ->when($compact, fn ($q) => $q->select($selectColumns))
                ->visibleTo($user)
                ->orderBy('nama_outlet');

            // Determine resource class based on compact mode
            $resourceClass = $compact ? RegisterCompactResource::class : RegisterResource::class;

            if ($request->filled('per_page')) {
                $registers = $query->paginate(min((int) $request->input('per_page'), 100));

                return $resourceClass::collection($registers)->additional([
                    'meta' => [
                        'code' => 200,
                        'status' => 'success',
                        'message' => 'fetch register success',
                        'pagination' => [
                            'current_page' => $registers->currentPage(),
                            'per_page' => $registers->perPage(),
                            'total' => $registers->total(),
                            'last_page' => $registers->lastPage(),
                            'has_more_pages' => $registers->hasMorePages(),
                        ],
                    ],
                    'errors' => null,
                ]);
            }

            $registers = $query->get();

            return $resourceClass::collection($registers)->additional([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'fetch register success',
                ],
                'errors' => null,
            ]);
        } catch (Exception $e) {
            Log::channel('noo')->error('Pengambilan register pending gagal', [
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function show(Request $request, int $id)
    {
        try {
            $user = Auth::user();

            $register = Register::with([
                'badanusaha', 'cluster', 'region', 'divisi', 'latestOutletRequest.allSteps',
                'matchedOutlet' => fn ($query) => $query->withoutTrashed()->visibleTo($user)->select('id', 'kode_outlet', 'nama_outlet'),
            ])
                ->visibleTo($user)
                ->findOrFail($id);

            return (new RegisterResource($register))->additional([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'berhasil',
                ],
                'errors' => null,
            ]);
        } catch (Exception $e) {
            Log::channel('noo')->warning('Tampilkan register gagal', [
                'user_id' => Auth::id(),
                'register_id' => $id,
                'error' => $e->getMessage(),
            ]);

            throw new ResourceNotFoundException('Register tidak ditemukan');
        }
    }

    protected function mapTargetToFileType(string $target): string
    {
        return [
            'poto_shop_sign' => 'register-photo',
            'poto_depan' => 'register-photo',
            'poto_kiri' => 'register-photo',
            'poto_kanan' => 'register-photo',
            'poto_ktp' => 'register-ktp',
            'video' => 'register-video',
        ][$target] ?? 'register-photo';
    }

    protected function resolveHierarchy(User $user, Request $request): array
    {
        $ids = $user->getOrganizationalIds();
        $cluster = null;

        $clusterId = $request->integer('cluster_id') ?: ($ids['cluster'][0] ?? null);
        if (! $clusterId && $request->filled('clus')) {
            $cluster = $this->resolveOrgByCodeOrName(Cluster::query(), $request->clus);
            $clusterId = $cluster?->id;
        } elseif ($clusterId) {
            $cluster = Cluster::find($clusterId);
        }

        $regionId = $request->integer('region_id') ?: ($ids['region'][0] ?? $cluster?->region_id);
        if (! $regionId && $request->filled('reg')) {
            $regionId = $this->resolveOrgByCodeOrName(Region::query(), $request->reg)?->id;
        }

        $divisiId = $request->integer('divisi_id') ?: ($ids['divisi'][0] ?? $cluster?->divisi_id);
        if (! $divisiId && $request->filled('div')) {
            $divisiId = $this->resolveOrgByCodeOrName(Division::query(), $request->div)?->id;
        }

        // Badan usaha selalu mengikuti divisi. Pivot user_badan_usaha bisa
        // berisi lebih dari satu badan usaha, jadi [0] belum tentu benar.
        $badanusahaId = $divisiId ? Division::withTrashed()->whereKey($divisiId)->value('badanusaha_id') : null;
        $badanusahaId = $badanusahaId ?: ($request->integer('badanusaha_id') ?: ($ids['badanusaha'][0] ?? $cluster?->badanusaha_id));
        if (! $badanusahaId && $request->filled('bu')) {
            $badanusahaId = $this->resolveOrgByCodeOrName(BadanUsaha::query(), $request->bu)?->id;
        }

        return [
            'badanusaha_id' => $badanusahaId,
            'divisi_id' => $divisiId,
            'region_id' => $regionId,
            'cluster_id' => $clusterId,
            'tm_id' => $user->tm?->id ?? $user->id,
        ];
    }

    protected function resolveOrgByCodeOrName(Builder $query, mixed $value)
    {
        if (is_numeric($value)) {
            return $query->whereKey($value)->first();
        }

        $code = OrganizationalName::formatCode((string) $value);

        return $query
            ->where(function (Builder $query) use ($code, $value): void {
                $query
                    ->where('code', $code)
                    ->orWhere('name', (string) $value);
            })
            ->first();
    }

    protected function isHierarchyIncomplete(array $hierarchy): bool
    {
        return in_array(null, [
            $hierarchy['badanusaha_id'],
            $hierarchy['divisi_id'],
            $hierarchy['region_id'],
            $hierarchy['cluster_id'],
        ], true);
    }

    protected function buildNotificationRecipients(User $user, array $hierarchy): array
    {
        $recipients = [];

        if ($user->tm?->id_notif) {
            $recipients[] = $user->tm->id_notif;
        }

        if ($hierarchy['region_id']) {
            $recipients = array_merge($recipients, User::query()
                ->whereNotNull('id_notif')
                ->whereHas('role', fn ($query) => $query->where('organizational_scope_level', 'region'))
                ->whereHas('regions', fn ($query) => $query->where('regions.id', $hierarchy['region_id']))
                ->pluck('id_notif')
                ->toArray());
        }

        if ($hierarchy['cluster_id']) {
            $recipients = array_merge($recipients, User::query()
                ->whereNotNull('id_notif')
                ->whereHas('role', fn ($query) => $query->where('organizational_scope_level', 'cluster'))
                ->whereHas('clusters', fn ($query) => $query->where('clusters.id', $hierarchy['cluster_id']))
                ->pluck('id_notif')
                ->toArray());
        }

        return array_values(array_unique(array_filter($recipients)));
    }

    protected function dispatchNotification(string $message, array $recipientIds): void
    {
        $normalizedRecipients = array_values(array_filter($recipientIds));

        if ($normalizedRecipients === []) {
            return;
        }

        Queue::push((new SendNotificationJob($message, $normalizedRecipients))->onQueue('notifications'));
    }

    /**
     * Custom attributes the register form must show for a hierarchy.
     *
     * Query: badanusaha_id, divisi_id, region_id, cluster_id, type (LEAD|NOO,
     * default NOO). With `register_id` the hierarchy is taken from that
     * register (used when upgrading a LEAD to NOO).
     */
    public function getRegisterAttributes(Request $request)
    {
        $validated = $request->validate([
            'register_id' => ['nullable', 'integer'],
            'badanusaha_id' => ['nullable', 'integer'],
            'divisi_id' => ['nullable', 'integer'],
            'region_id' => ['nullable', 'integer'],
            'cluster_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string', 'in:LEAD,NOO,lead,noo'],
        ]);

        if (isset($validated['register_id'])) {
            $register = Register::visibleTo(Auth::user())->find((int) $validated['register_id']);

            if (! $register) {
                throw new ResourceNotFoundException('Register tidak ditemukan');
            }

            $validated['badanusaha_id'] = $register->badanusaha_id;
            $validated['divisi_id'] = $register->divisi_id;
            $validated['region_id'] = $register->region_id;
            $validated['cluster_id'] = $register->cluster_id;
        } else {
            $this->assertHierarchyAccessible(Auth::user(), $validated);
        }

        $registerType = strtoupper($validated['type'] ?? 'NOO');

        $attributes = $this->registerAttributes->resolveForIds(
            isset($validated['badanusaha_id']) ? (int) $validated['badanusaha_id'] : null,
            isset($validated['divisi_id']) ? (int) $validated['divisi_id'] : null,
            isset($validated['region_id']) ? (int) $validated['region_id'] : null,
            isset($validated['cluster_id']) ? (int) $validated['cluster_id'] : null,
            $registerType,
        );

        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'berhasil',
            ],
            'data' => $attributes->map(fn ($attribute) => $attribute->toDefinition($registerType))->values(),
            'errors' => null,
        ]);
    }

    /**
     * Hierarchy IDs sent by the client must lie within the user's own
     * organizational scope (assigned levels and everything below them), so a
     * scoped user cannot read another division's attribute definitions.
     *
     * @param  array<string, mixed>  $ids
     */
    protected function assertHierarchyAccessible(User $user, array $ids): void
    {
        if (! $user->role) {
            throw new UnauthorizedException;
        }

        if ($user->role->hasFullAccess()) {
            return;
        }

        $assigned = $user->getOrganizationalIds();
        $expanded = $user->getExpandedOrganizationalIds();

        foreach (['badanusaha_id' => 'badanusaha', 'divisi_id' => 'divisi', 'region_id' => 'region', 'cluster_id' => 'cluster'] as $field => $level) {
            if (! isset($ids[$field])) {
                continue;
            }

            $allowed = array_map('intval', array_merge($assigned[$level] ?? [], $expanded[$level] ?? []));

            if (! in_array((int) $ids[$field], $allowed, true)) {
                throw new ForbiddenException('Struktur organisasi di luar akses Anda');
            }
        }
    }
}
