@php($here = fn (string ...$names) => request()->routeIs(...$names) ? 'aria-current=page' : '')
<a href="{{ route('home') }}" {{ $here('home', 'projects.*', 'sites.*', 'estimates.*', 'requests*', 'stock*', 'receipts*', 'reports*') }}>Layihələr</a>
@can('see-purchases')<a href="{{ route('purchases') }}" {{ $here('purchases*', 'orders*') }}>Satınalma</a>
<a href="{{ route('suppliers') }}" {{ $here('suppliers*') }}>Təchizatçılar</a>@endcan
@can('see-money')<a href="{{ route('invoices') }}" {{ $here('invoices*', 'payments*', 'expenses*', 'cash*') }}>Maliyyə</a>@endcan
@can('edit-projects')<a href="{{ route('customers') }}" {{ $here('customers*') }}>Sifarişçilər</a>@endcan
@can('manage-users')<a href="{{ route('users') }}" {{ $here('users*') }}>Əməkdaşlar</a>@endcan
@can('direct')<a href="{{ route('journal') }}" {{ $here('journal') }}>Jurnal</a>@endcan
