<div class="modal fade" id="addEmpModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 p-2">
            <div class="modal-header border-0 pb-0">
                <h5 class="fw-bold modal-title" style="color: var(--app-dark);">Add New Employee</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="addEmpForm">
                    <div class="mb-3">
                        <select id="empSource" class="form-select app-input">
                            <option value="new">Create a new employee account</option>
                            <option value="existing">Add an existing employee</option>
                        </select>
                    </div>
                    <div id="existingEmployeeField" class="mb-3 d-none">
                        <select id="existingEmployeeSelect" class="form-select app-input" disabled>
                            <option value="">Select an existing employee...</option>
                        </select>
                    </div>
                    <div id="newEmployeeFields">
                        <div class="mb-2">
                            <input type="text" id="empName" class="form-control app-input" placeholder="Full Name" required>
                        </div>
                        <div class="mb-2">
                            <input type="email" id="empEmail" class="form-control app-input" placeholder="Email Address" required>
                        </div>
                        <div class="mb-2">
                            <input type="tel" id="empPhone" class="form-control app-input" placeholder="Phone Number" maxlength="30">
                        </div>
                        <div class="mb-2">
                            <input type="text" id="empDesignation" class="form-control app-input" placeholder="Designation" maxlength="255">
                        </div>
                        <div class="mb-2 position-relative">
                            <input type="password" id="empPassword" class="form-control app-input pe-5" placeholder="Initial password (min 12 characters)" minlength="12" autocomplete="new-password" required>
                            <button type="button" class="btn position-absolute top-50 end-0 translate-middle-y border-0 text-secondary px-3" id="toggleEmpPassword" aria-label="Show password" aria-pressed="false">
                                <i class="bi bi-eye-fill"></i>
                            </button>
                        </div>
                        <div class="mb-3">
                            <select id="empDeptSelect" class="form-select app-input">
                                <option value="">Select Department...</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <select id="empRoleSelect" class="form-select app-input" required>
                                <option value="employee">Employee</option>
                                <option value="admin">Admin</option>
                                <option value="admin,employee">Dual user (Admin and employee)</option>
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-app-dark w-100" id="saveEmployeeButton">Save Employee</button>
                </form>
            </div>
        </div>
    </div>
</div>

<script nonce="{{ $cspNonce }}">
    document.getElementById('toggleEmpPassword').addEventListener('click', function () {
        const passwordInput = document.getElementById('empPassword');
        const isHidden = passwordInput.type === 'password';
        passwordInput.type = isHidden ? 'text' : 'password';
        this.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        this.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
        this.querySelector('i').className = isHidden ? 'bi bi-eye-slash-fill' : 'bi bi-eye-fill';
        passwordInput.focus();
    });

    const userRoles = String(JSON.parse(localStorage.getItem('user_info') || '{}').role || '')
        .split(',')
        .map(role => role.trim());

    if (!userRoles.includes('admin') && !userRoles.includes('super_admin')) {
        document.querySelectorAll('#empRoleSelect option[value="admin"], #empRoleSelect option[value="admin,employee"]')
            .forEach(option => option.remove());
    }
    if (!userRoles.includes('admin') && !userRoles.includes('super_admin')) {
        document.querySelectorAll('#empRoleSelect option:not([value="employee"])')
            .forEach(option => option.remove());
    }

    const employeeSource = document.getElementById('empSource');
    const existingEmployeeField = document.getElementById('existingEmployeeField');
    const existingEmployeeSelect = document.getElementById('existingEmployeeSelect');
    const newEmployeeFields = document.getElementById('newEmployeeFields');
    const newEmployeeInputs = [...newEmployeeFields.querySelectorAll('input, select, button')];

    employeeSource.addEventListener('change', async () => {
        const addingExisting = employeeSource.value === 'existing';
        existingEmployeeField.classList.toggle('d-none', !addingExisting);
        existingEmployeeSelect.disabled = !addingExisting;
        existingEmployeeSelect.required = addingExisting;
        newEmployeeFields.classList.toggle('d-none', addingExisting);
        newEmployeeInputs.forEach(input => input.disabled = addingExisting);
        document.getElementById('saveEmployeeButton').textContent = addingExisting
            ? 'Add to My Team'
            : 'Save Employee';

        if (addingExisting) await loadAvailableEmployees();
    });

    async function loadAvailableEmployees() {
        try {
            const response = await apiFetch('/api/employees/available');
            const employees = await response.json();
            if (!response.ok) throw new Error(employees.message || 'Unable to load existing employees.');

            existingEmployeeSelect.innerHTML = '<option value="">Select an existing employee...</option>' + employees.map(employee => {
                const details = [employee.email, employee.designation, employee.department].filter(Boolean).join(' · ');
                return `<option value="${Number(employee.id)}">${escapeHtml(employee.name)}${details ? ` (${escapeHtml(details)})` : ''}</option>`;
            }).join('');
        } catch (error) {
            existingEmployeeSelect.innerHTML = '<option value="">Employees could not be loaded</option>';
            window.alert(error.message);
        }
    }

    document.getElementById('addEmpForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        try {
            const addingExisting = employeeSource.value === 'existing';
            const endpoint = addingExisting
                ? `/api/employees/${Number(existingEmployeeSelect.value)}/attach`
                : '/api/employees';
            const body = addingExisting ? {} : {
                name: document.getElementById('empName').value,
                email: document.getElementById('empEmail').value,
                phone: document.getElementById('empPhone').value,
                designation: document.getElementById('empDesignation').value,
                password: document.getElementById('empPassword').value,
                department_id: document.getElementById('empDeptSelect').value || null,
                role: document.getElementById('empRoleSelect').value
            };
            const res = await apiFetch(endpoint, {
                method: 'POST',
                body: JSON.stringify(body)
            });
            const result = await res.json();
            if (!res.ok) throw new Error(result.message || 'Failed to create employee.');
            form.reset();
            employeeSource.dispatchEvent(new Event('change'));
            bootstrap.Modal.getInstance(document.getElementById('addEmpModal'))?.hide();
            fetchEmployeesAndDepts();
        } catch (error) {
            window.alert(error.message);
        } finally {
            button.disabled = false;
        }
    });
</script>