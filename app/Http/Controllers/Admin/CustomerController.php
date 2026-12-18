<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveCustomerRequest;
use App\Models\Customer;
use App\Services\CustomerDirectoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerDirectoryService $directoryService,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'q' => (string) $request->query('q', ''),
            'source' => (string) $request->query('source', 'all'),
            'segment' => (string) $request->query('segment', 'all'),
        ];

        return Inertia::render('Admin/Customers/Index', [
            'customers' => $this->directoryService->getPaginatedCustomers($filters, 15),
            'filters' => $filters,
            'stats' => $this->directoryService->getDashboardStats(),
        ]);
    }

    public function show(Customer $customer): Response
    {
        $detail = $this->directoryService->getCustomerDetail($customer);

        return Inertia::render('Admin/Customers/Show', $detail);
    }

    public function store(SaveCustomerRequest $request): RedirectResponse
    {
        try {
            $customer = $this->directoryService->createManualCustomer($request->validated());

            return redirect()
                ->route('admin.customers.show', $customer)
                ->with('success', "Cliente «{$customer->name}» registrado correctamente.");
        } catch (InvalidArgumentException $e) {
            return back()
                ->withErrors(['phone' => $e->getMessage()])
                ->withInput();
        }
    }

    public function update(SaveCustomerRequest $request, Customer $customer): RedirectResponse
    {
        try {
            $updated = $this->directoryService->updateCustomer($customer, $request->validated());

            return back()->with('success', "Ficha de «{$updated->name}» actualizada correctamente.");
        } catch (InvalidArgumentException $e) {
            return back()
                ->withErrors(['phone' => $e->getMessage()])
                ->withInput();
        }
    }
}
