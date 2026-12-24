<?php

namespace App\Controllers\Admin;

use App\Controllers\AdminController;
use App\Libraries\SettingValues;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use App\Libraries\SyntaxProcessor;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\Files\UploadedFile;
use Psr\Log\LoggerInterface;

class Entries extends AdminController
{
    // Instance of SyntaxProcessor for handling code or text formatting
    protected SyntaxProcessor $syntaxProcessor;

    // Path where uploaded files will be stored, varies by environment
    protected string $uploadDestination;

    // Initialize controller, helpers, and environment-specific settings
    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        // Do Not Edit This Line: Call parent initialization
        parent::initController($request, $response, $logger);

        // Retrieve the syntax processor helper instance
        $this->syntaxProcessor = new SyntaxProcessor();

        // Determine upload directory based on current environment
        if (ENVIRONMENT === 'production') {
            $this->uploadDestination = 'uploads' . DIRECTORY_SEPARATOR;
        } else {
            $this->uploadDestination = '.hyper-dev' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR;
        }
    }

    // Show the entries list page with pagination and action links
    public function index(): string
    {
        // Get the user's preferred page length for the entries datatable (default to 10)
        $this->data['pageLength'] = service('settings')
            ->get('App.datatableEntriesPerPage', ('user:' . user_id())) ?: 10;

        // Set the page title using the language file
        $this->data['title'] = lang('Admin.entries');

        // Define action URLs for new, edit, delete, restore, and purge operations
        $this->data['links'] = [
            // The ID placeholder must be separate from the base URL to avoid URL encoding
            'new' => base_url('admin/entries') . '/{id}/new',
            'edit' => base_url('admin/entries') . '/{modelId}/{id}/edit',
            'delete' => base_url('admin/entries/delete'),
            'restore' => base_url('admin/entries/restore'),
            'purge' => base_url('admin/entries/purge-deleted'),
        ];

        /* Filters */

        // Allow other modules or hooks to modify the data before rendering
        $this->data = $this->hooks->filter(
            hook('Backend.controller:entries:index:data'),
            $this->data
        );

        /* End of filters */

        // Render the entries view template with the prepared data
        return render('admin/entries', $this->data);
    }

    public function new($model_id)
    {
        $hooks = $this->hooks;
        $action = 'new';

        $modelId = $model_id ?: $this->request->getGet('model_id');

        // Check if the model ID is empty
        if (empty($modelId))
            return redirect('admin/entries')
                ->with('error', lang('Admin.noModelFound'));

        $model = service('modelStore')->findArray($modelId);

        // Check if the model does not exist
        if (!$model)
            return redirect('admin/entries')
                ->with('error', lang('Admin.noModelFoundWithIdx', ['x' => $modelId]));

        $this->data['model'] = $model;
        $this->data['processed_model_fields'] = $this->syntaxProcessor->process($model['fields']); // Process data syntax on the model fields
        $this->data['title'] = lang('Admin.newx', ['x' => $model['name']]);
        $this->data['type'] = $action;

        /* Register views */

        $hooks->register(hook('Backend.view:entries:new'), function () use ($model, $action) {
            return render('admin/partials/entries_form', [
                'action' => $action,
                'formAction' => base_url('admin/entries'),
                'model' => $model
            ]);
        });

        /* End of register views */

        return render('admin/entries_action', array_merge($this->data, [
            'action' => 'new'
        ]));
    }

    public function edit($modelId, $id)
    {
        $hooks = $this->hooks;
        $action = 'edit';

        /* Entry */

        $entry = service('entryStore')->findArray($id);

        // Check if the entry exists
        if (!$entry)
            return redirect('admin/entries')
                ->with('error', lang('Admin.noEntryFoundWithIdx', ['x' => $id]));

        // The model named in the address may be another one, so the entry's own model decides.
        if (! service('modelAccess')->canOpen(auth()->user(), $entry['model_id'])) {
            return redirect()->route('dashboard')->with('error', lang('Auth.notEnoughPrivilege'));
        }

        /* End of entry */

        /* Model */

        $model = service('modelStore')->findArray($modelId);

        // Check if the model exists
        if (empty($model))
            return redirect('admin/entries')
                ->with('error', lang('Admin.noModelFoundWithIdx', ['x' => $modelId]));

        /* End of model */

        /* View data */
        // View data should be declared before filter hooks to allow modification

        $this->data['model'] = $model;
        $this->data['processed_model_fields'] = $this->syntaxProcessor->process($model['fields']); // Process data syntax on model fields
        $this->data['entry'] = $entry;

        // Page title
        $this->data['title'] = lang('Admin.editx', ['x' => $entry['model_name']]);

        /* End of view data */

        /* Hooks */

        // Filtered data
        // Passes controller data to the hook
        $this->data = $hooks->filter(hook('Backend.controller:entries:edit:data'), $this->data);

        // Hook for entry edit
        // Passes the model and entry data to the hook
        $hooks->trigger(hook('Backend.controller:entries:edit'), [$this->data]);

        /* End of hooks */

        /* Register views */

        $hooks->register(hook('Backend.view:entries:edit'), function () use ($modelId, $entry, $action) {
            $entryId = $entry['id'];

            return render('admin/partials/entries_form', [
                'action' => $action,
                'formAction' => base_url('admin/entries/' . $entry['id']),
                'deleteFormAction' => base_url("admin/model/{$modelId}/{$entryId}/delete"),
                'entry' => $entry
            ]);
        });

        /* End of register views */

        return render('admin/entries_action', array_merge($this->data, [
            'action' => 'edit'
        ]));
    }

    public function create()
    {

        $rules = [
            'model_id' => 'required',
            'fields' => 'required',
        ];

        $data = $this->request->getPost(array_keys($rules));

        // Validate data – using CodeIgniter’s built-in validation.
        if (!$this->validateData($data, $rules)) {
            return $this->respond(implode(" ", $this->validator->getErrors()), withInput: true, success: false);
        }

        // Get the validated data.
        $validData = $this->validator->getValidated();
        $userId = auth()->user()->id;

        $modelId = $this->wholeNumbers($validData['model_id']);
        if ($modelId === null || count($modelId) !== 1) {
            return $this->respond(lang('Admin.noModelFound'), statusCode: 400, success: false);
        }
        if (! service('modelAccess')->canOpen(auth()->user(), $modelId[0])) {
            return $this->respond(lang('Auth.notEnoughPrivilege'), statusCode: 403, success: false);
        }
        $validData['model_id'] = $modelId[0];

        // Process file uploads. This returns an array of file URLs and a log array.
        list($fileUrls, $fileLog) = $this->processUploadedFiles();

        if (!empty($fileLog['file_errors'])) {

            $fileErrors = [];
            foreach ($fileLog['file_errors'] as $error) {
                array_push($fileErrors, $error['error_message']);
            }

            return $this->respond(implode(' ', $fileErrors), success: false);
        }

        try {

            // Prepare final data
            $finalData = $validData;

            // Update meta fields with any file URLs.
            $finalData['fields'] = $this->updateMetaFields($validData['fields'], $fileUrls);

            // Delegate the creation process to the service
            $entryId = service('entryStore')->create($finalData, $userId);
        } catch (DatabaseException $e) {
            return $this->respond(SettingValues::hide($e->getMessage()), statusCode: 500, success: false);
        }

        return $this->respond(lang('Admin.entryxSuccessfullyCreated', ['x' => $entryId]), 'admin/entries');
    }

    public function update($id)
    {
        if (! $this->mayOpenEntries([(int) $id])) {
            return $this->respond(lang('Auth.notEnoughPrivilege'), statusCode: 403, success: false);
        }

        $rules = [
            'fields' => 'required',
        ];

        $data = $this->request->getPost(array_keys($rules));

        // Validate data – using CodeIgniter’s built-in validation.
        if (!$this->validateData($data, $rules)) {
            return $this->respond(implode(" ", $this->validator->getErrors()), withInput: true, success: false);
        }

        // Get the validated data.
        $validData = $this->validator->getValidated();
        $userId = auth()->user()->id;

        // Process file uploads. This returns an array of file URLs and a log array.
        list($fileUrls, $fileLog) = $this->processUploadedFiles();

        if (!empty($fileLog['file_errors'])) {

            $fileErrors = [];
            foreach ($fileLog['file_errors'] as $error) {
                array_push($fileErrors, $error['error_message']);
            }

            return $this->respond(implode(' ', $fileErrors), success: false);
        }

        try {

            // Prepare final data
            $finalData = $validData;

            // Update meta fields with any file URLs.
            $finalData['fields'] = $this->updateMetaFields($validData['fields'], $fileUrls);

            // Delegate the creation process to the service
            service('entryStore')->update($id, $finalData, $userId);
        } catch (DatabaseException $e) {
            return $this->respond(SettingValues::hide($e->getMessage()), statusCode: 500, success: false);
        }

        return $this->respond(lang('Admin.entryxSuccessfullySaved', ['x' => $id]), 'admin/entries');
    }

    public function delete($modelId = null, $id = null)
    {
        /* Validation */

        // Retrieve an array of IDs from POST data
        $ids = $this->request->getPost('ids') ?: ($id ? [$id] : []);

        // If we still don't have any IDs, respond accordingly.
        if (empty($ids)) {
            return $this->respond(lang('Admin.noEntrySelected'), statusCode: 400, success: false);
        }

        $ids = $this->wholeNumbers($ids);
        if ($ids === null) {
            return $this->respond(lang('Admin.noEntrySelected'), statusCode: 400, success: false);
        }
        if (! $this->mayOpenEntries($ids)) {
            return $this->respond(lang('Auth.notEnoughPrivilege'), statusCode: 403, success: false);
        }

        /* End of validation */

        /* Action */

        // Get the current authenticated user's ID (using CI Shield)
        $deleterId = auth()->user()->id;

        try {
            // Delete entries and data
            service('entryStore')->trash($ids, $deleterId);
        } catch (DatabaseException $e) {
            return $this->respond(SettingValues::hide($e->getMessage()), statusCode: 500, success: false);
        }

        /* End of action */

        /* Response */

        $deletedEntries = service('entryStore')->trashed($ids);

        // Build a success response.
        $successMessage = (count($deletedEntries) > 1) ? lang('Admin.entriesSuccessfullyDeleted') : lang('Admin.entryxSuccessfullyDeleted', ['x' => $deletedEntries[0]['model_name']]);

        return $this->respond(
            $successMessage,
            $modelId ? "admin/model/$modelId" : null
        );

        /* End of response */
    }

    public function purgeDeleted()
    {

        /* Validation */

        $deleteableEntries = service('entryStore')->countTrashed();

        if (!$deleteableEntries) {
            return $this->response->setStatusCode(400, lang('Admin.trashIsEmpty'));
        }

        /* End of validation */

        /* Action */

        try {
            service('entryStore')->emptyTrash();
        } catch (DatabaseException $e) {
            return $this->respond(SettingValues::hide($e->getMessage()), statusCode: 500, success: false);
        }

        /* End of action */

        /* Response */

        return $this->respond(lang('Admin.entriesSuccessfullyDeleted'));

        /* End of response */
    }

    public function restore($id = null)
    {
        /* Validation */

        // Retrieve an array of IDs from POST data.
        $ids = $this->request->getPost('ids') ?: ($id ? [$id] : []);

        // If we still don't have any IDs, respond accordingly.
        if (empty($ids)) {
            return $this->respond(lang('Admin.noEntrySelected'), statusCode: 400, success: false);
        }

        $ids = $this->wholeNumbers($ids);
        if ($ids === null) {
            return $this->respond(lang('Admin.noEntrySelected'), statusCode: 400, success: false);
        }
        if (! $this->mayOpenEntries($ids)) {
            return $this->respond(lang('Auth.notEnoughPrivilege'), statusCode: 403, success: false);
        }

        // List all deleted entries
        $entries = service('entryStore')->trashed($ids);

        // List restorable entry ids
        $restorableEntryIds = [];

        // List unrestorable entry ids
        $unrestorableEntryIds = [];

        foreach ($entries as $entry) {
            $modelId = $entry['model_id'];

            $model = service('modelStore')->exists($modelId);

            // If the model exists, restore the entry
            if ($model) {
                $restorableEntryIds[] = $entry['id'];
            } else {
                $unrestorableEntryIds[] = $entry['id'];
            }
        }

        if (empty($restorableEntryIds) && $unrestorableEntryIds) {
            return $this->respond(lang('Admin.noRestorableEntriesFound'), statusCode: 400, success: false);
        }

        /* End of validation */

        /* Action */

        try {
            service('entryStore')->restore($ids);
        } catch (DatabaseException $e) {
            return $this->respond(SettingValues::hide($e->getMessage()), statusCode: 500, success: false);
        }

        /* End of action */

        /* Response */

        // Prepare a success message.
        $successMessage = (count($entries) > 1) ? lang('Admin.xentriesSuccessfullyRestored', ['x' => count($restorableEntryIds)]) : lang('Admin.entryxSuccessfullyRestored', ['x' => $entries[0]['model_name']]);

        // If unrestorable entries exist
        if (!empty($unrestorableEntryIds)) {
            $successMessage .= ' ' . lang('Admin.unableToRestorexEntries', ['x' => count($unrestorableEntryIds)]);
        }

        return $this->respond($successMessage);

        /* End of response */
    }

    /**
     * Read ids as whole numbers, or null when a value is anything else, so the id that is checked is the id that is written.
     *
     * @return list<int>|null
     */
    private function wholeNumbers(mixed $values): ?array
    {
        $ids = [];
        foreach ((array) $values as $value) {
            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                return null;
            }
            $ids[] = (int) $value;
        }

        return $ids;
    }

    /**
     * Tell whether the user's groups may open the model of every one of these entries, trashed ones included.
     *
     * An id that names no entry is passed over, for the action itself to answer.
     *
     * @param list<int> $ids
     */
    private function mayOpenEntries(array $ids): bool
    {
        $entries = service('entryStore')->trashed($ids) ?: [];
        foreach ($ids as $id) {
            if ($live = service('entryStore')->findArray($id)) {
                $entries[] = $live;
            }
        }

        foreach ($entries as $entry) {
            if (! service('modelAccess')->canOpen(auth()->user(), $entry['model_id'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Process any uploaded files.
     *
     * Loops through the uploaded files, moves them to a designated folder, 
     * and collects the resulting URLs.
     *
     * @return array  [fileUrls, log]
     */
    protected function processUploadedFiles(): array
    {
        helper('hyper_directory');

        $files = $this->request->getFiles();
        $fileUrls = [];
        $log = [];

        if ($files) {
            foreach ($files as $fileInputName => $uploadedFiles) {
                // Ensure it's an array (wrap single file in an array).
                if (!is_array($uploadedFiles)) {
                    $uploadedFiles = [$uploadedFiles];
                }

                foreach ($uploadedFiles as $file) {
                    if ($file instanceof UploadedFile) {
                        if ($file->isValid() && !$file->hasMoved()) {
                            // Log file details (for debugging purposes).
                            $log['file_details'][] = [
                                'input_name' => $fileInputName,
                                'original_name' => $file->getClientName(),
                                'temp_path' => $file->getTempName(),
                                'file_size' => $file->getSize(),
                                'file_type' => $file->getMimeType(),
                            ];

                            // Use a slugified original name and a random name component.
                            $originalName = url_title(pathinfo($file->getClientName(), PATHINFO_FILENAME), '-', false);
                            $randomName = $file->getRandomName();
                            $storedName = $originalName . '-' . $randomName;

                            // The file lands in the web root, so only a type that neither the server nor a browser runs is kept.
                            if (!is_safe_upload($file, $storedName)) {
                                $log['file_errors'][] = ['input_name' => $fileInputName, 'error_message' => lang('Admin.fileTypeNotAllowed')];
                                continue;
                            }

                            // @TODO: Make the destination path configurable.
                            // Final destination path (adjust as necessary).
                            $destination = FCPATH . $this->uploadDestination;

                            // Move the file.
                            $file->move($destination, $storedName);

                            // Record the relative URL.
                            $fileUrls[$fileInputName][] = $this->uploadDestination . $storedName;
                        } else {
                            // If the file is invalid, log the error.
                            $log['file_errors'][] = [
                                'input_name' => $fileInputName,
                                'error_message' => $file->getErrorString(),
                            ];
                        }
                    }
                }
            }
        }

        return [$fileUrls, $log];
    }

    /**
     * Update meta fields with file URLs.
     *
     * This method decodes the existing JSON meta field data, merges in file upload URLs,
     * and returns an updated JSON string.
     *
     * @param string|null $metaJson  The original JSON string.
     * @param array       $fileUrls  Uploaded file URLs keyed by input name.
     *
     * @return string  Updated JSON-encoded meta data.
     */
    protected function updateMetaFields(?string $metaJson, array $fileUrls): string
    {
        // Decode the original meta data (now already in key-value format).
        $metaDataAssoc = json_decode($metaJson, true) ?? [];

        // Overwrite or add file URLs.
        foreach ($fileUrls as $fileInputName => $urls) {
            $metaDataAssoc[$fileInputName] = $urls;
        }

        // log_message('debug', "updateMetaFields: " . json_encode($metaDataAssoc, JSON_PRETTY_PRINT));

        return json_encode($metaDataAssoc);
    }

    protected function validateUserGroup($entryUserGroups, $userGroups): bool
    {
        $entryUserGroupsArray = json_decode($entryUserGroups ?? '', true);
        if (empty($entryUserGroupsArray))
            return true;

        return !empty(array_intersect($entryUserGroupsArray, $userGroups));
    }
}
