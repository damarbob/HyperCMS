<?php

namespace PagingSystem\Controllers;

use App\Data\Entries\EntryStatus;
use App\Modules\ModuleController;
use InvalidArgumentException;
use PagingSystem\Libraries\PageAddress;
use PagingSystem\Libraries\Pages;
use RuntimeException;

/**
 * The screen that makes a page. It asks for what a page cannot do without, a title and an address, and which header it
 * takes, and then opens the editor on the new page. A page of a model that keeps drafts starts as a draft, so an empty
 * page is not shown to visitors.
 */
class NewPage extends ModuleController
{
    public const TITLE_LIMIT = 200;

    public function index()
    {
        $model = $this->model();
        if ($model === null) {
            return $this->leave(base_url('admin'), lang('PagingSystem.newPageNotAllowed'));
        }

        return $this->screen($model, ['title' => '', 'address' => '', 'header' => null]);
    }

    public function create()
    {
        $model = $this->model();
        if ($model === null) {
            return $this->leave(base_url('admin'), lang('PagingSystem.newPageNotAllowed'));
        }

        $posted  = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $title   = $posted($this->request->getPost('title'));
        $address = PageAddress::clean($posted($this->request->getPost('address')));
        $header  = $posted($this->request->getPost('header'));
        $header  = ctype_digit($header) ? (int) $header : null;
        // A form sent without scripts has no address until the title makes one here.
        if ($address === '') {
            $address = PageAddress::fromTitle($title);
        }
        $values = ['title' => $title, 'address' => $address, 'header' => $header];
        $pages  = $this->pages();

        $errors = [];
        if ($title === '' || mb_strlen($title) > self::TITLE_LIMIT) {
            $errors['title'] = lang('PagingSystem.titleNeeded', ['max' => self::TITLE_LIMIT]);
        }
        $problem = PageAddress::problem($address);
        if ($problem === null && $pages->addressTaken($address)) {
            $problem = 'addressTaken';
        }
        if ($problem !== null) {
            $errors['address'] = lang('PagingSystem.' . $problem);
        }
        if ($header !== null && $pages->part($header) === null) {
            $errors['header'] = lang('PagingSystem.headerGone');
        }
        if ($errors !== []) {
            $this->response->setStatusCode(422);

            return $this->screen($model, $values, $errors);
        }

        $fields = [Pages::TITLE => $title, Pages::URL => $address, Pages::HTML => '', Pages::CSS => '', Pages::PROJECT => ''];
        if ($header !== null) {
            $fields[Pages::HEADER] = $header;
        }

        try {
            $id = service('entryStore')->create([
                'model_id' => (int) $model['id'],
                'status'   => empty($model['has_drafts']) ? EntryStatus::PUBLISHED : EntryStatus::DRAFT,
                'fields'   => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ], (int) auth()->id());
        } catch (InvalidArgumentException | RuntimeException $e) {
            log_message('error', 'A new page could not be made. {message}', ['message' => $e->getMessage()]);
            $this->response->setStatusCode(500);

            return $this->screen($model, $values, ['title' => lang('PagingSystem.pageNotMade')]);
        }

        return redirect()->to(base_url('admin/editor?entry_id=' . $id));
    }

    /**
     * The page model, when one is chosen and the person may add entries to it. Null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private function model(): ?array
    {
        $id    = $this->pages()->modelId('page');
        $model = $id === null ? false : service('modelStore')->findArray($id);

        return is_array($model) && $this->allowed('entries.create', $id) ? $model : null;
    }

    /**
     * @param array<string, mixed>                                 $model
     * @param array{title: string, address: string, header: ?int} $values
     * @param array<string, string>                                $errors By the name of the box.
     */
    private function screen(array $model, array $values, array $errors = []): string
    {
        return $this->page('PagingSystem\Views\new_page', [
            'title'   => lang('PagingSystem.newPage'),
            'crumbs'  => [[(string) $model['name'], base_url('admin/model/' . (int) $model['id'])], [lang('PagingSystem.newPage'), null]],
            'values'  => $values,
            'errors'  => $errors,
            'headers' => $this->pages()->partChoices('header'),
            'drafts'  => ! empty($model['has_drafts']),
            'urls'    => ['save' => base_url('admin/pages/new'), 'list' => base_url('admin/model/' . (int) $model['id']), 'site' => base_url()],
        ]);
    }

    private function pages(): Pages
    {
        return new Pages(service('modules'), service('entryStore'), new \App\Data\WriteVersions());
    }
}
