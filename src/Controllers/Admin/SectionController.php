<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Text;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Section;

/**
 * Departments and categories: add, rename, reorder and delete. A new one's slug is made from its name and never
 * changes (it is part of the shop's addresses). One with products cannot be deleted, nor the last one.
 */
abstract class SectionController extends AdminController
{
    public function __construct(protected readonly Section $sections)
    {
    }

    /** "department" or "category", for messages. */
    abstract protected function label(): string;

    /** The longest slug. */
    abstract protected function slugMax(): int;

    /** @return array<string, mixed> Validation rules beyond the name and order. */
    abstract protected function rules(): array;

    /**
     * Checks and completes the data before it is saved.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $before null for a new one
     * @return array<string, mixed>
     */
    abstract protected function prepare(array $data, ?array $before): array;

    /** Refuses a new slug the shop cannot use (departments: the website's own addresses). */
    protected function checkSlug(string $slug): void
    {
    }

    /** GET: every one in staff order, with its number of products. */
    public function index(Request $request): Response
    {
        return Response::data($this->sections->withCounts());
    }

    /** POST {name, sort_order?, …} */
    public function store(Request $request): Response
    {
        $data = $this->validated($request, null);
        $data['slug'] = Text::slug($data['name'], $this->slugMax());
        if ($data['slug'] === '') {
            throw new ValidationException(['name' => 'Use letters or numbers in the name.']);
        }
        if ($this->sections->slugExists($data['slug'])) {
            throw new ValidationException(['name' => sprintf('Another %s already has the web address “%s”. Choose another name.', $this->label(), $data['slug'])]);
        }
        $this->checkSlug($data['slug']);

        return Response::data($this->present($this->sections->create($data)), [], 201);
    }

    /** PUT /{id} {name, sort_order?, …}: the slug stays. */
    public function update(Request $request): Response
    {
        $before = $this->findOrFail($request);
        $data = $this->validated($request, $before);
        $this->sections->updateById($before['id'], $data);

        return Response::data($this->present($before['id']));
    }

    /** DELETE /{id} */
    public function destroy(Request $request): Response
    {
        $section = $this->findOrFail($request);
        $products = $this->sections->productCount($section['id']);
        if ($products > 0) {
            throw new HttpException(409, 'in_use', sprintf(
                '%s has %d product%s. Move %s to another %s first.',
                $section['name'],
                $products,
                $products === 1 ? '' : 's',
                $products === 1 ? 'it' : 'them',
                $this->label(),
            ));
        }
        if ($this->sections->count() <= 1) {
            throw new HttpException(409, 'last_one', "The shop needs at least one {$this->label()}.");
        }
        $this->sections->delete($section['id']);

        return Response::noContent();
    }

    /** @return array<string, mixed> */
    private function present(int $id): array
    {
        return (array) $this->sections->find($id) + ['products' => $this->sections->productCount($id)];
    }

    /** @return array<string, mixed> */
    private function findOrFail(Request $request): array
    {
        return $this->sections->find($this->id($request)) ?? throw HttpException::notFound("This {$this->label()} does not exist.");
    }

    /**
     * @param array<string, mixed>|null $before
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?array $before): array
    {
        $data = Validator::make($request->all(), [
            'name' => 'required|string|max:' . Section::NAME_MAX,
            'sort_order' => 'nullable|int|min:0|max:1000000',
        ] + $this->rules())->validate();
        if ($this->sections->nameExists($data['name'], $before['id'] ?? null)) {
            throw new ValidationException(['name' => "Another {$this->label()} has this name."]);
        }
        if (!isset($data['sort_order'])) {
            unset($data['sort_order']);
        }

        return $this->prepare($data, $before);
    }
}
