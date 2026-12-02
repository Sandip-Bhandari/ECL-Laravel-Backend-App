<div class="modal fade" id="addDeptModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 p-2">
            <div class="modal-header border-0 pb-0">
                <h5 class="fw-bold modal-title" style="color: var(--app-dark);">New Department</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <div class="form-label fw-semibold mb-1">Departments already in the database</div>
                    <div id="existingDepartmentsState" class="small text-muted mb-2" role="status">Loading departments...</div>
                    <div class="border rounded-3 p-2" style="max-height: 180px; overflow-y: auto;">
                        <ul id="existingDepartmentsList" class="list-group list-group-flush small mb-0"></ul>
                    </div>
                </div>
                <form id="addDeptForm">
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="deptName">Add a department if it does not exist</label>
                        <input type="text" id="deptName" class="form-control app-input" placeholder="Department Name" maxlength="255" required>
                        <div id="deptNameFeedback" class="small mt-1" role="status"></div>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-app-dark px-4" disabled>Create</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script nonce="{{ $cspNonce }}">
    let existingDepartments = [];
    let departmentsLoaded = false;

    async function loadExistingDepartments() {
        const state = document.getElementById('existingDepartmentsState');
        const list = document.getElementById('existingDepartmentsList');
        const createButton = document.querySelector('#addDeptForm button[type="submit"]');
        departmentsLoaded = false;
        createButton.disabled = true;
        state.textContent = 'Loading departments...';
        list.innerHTML = '';

        try {
            const response = await apiFetch('/api/departments?include_inactive=1');
            const departments = await response.json();
            if (!response.ok) throw new Error(departments.message || 'Unable to load departments.');

            existingDepartments = Array.isArray(departments) ? departments : [];
            departmentsLoaded = true;
            if (!existingDepartments.length) {
                state.textContent = 'No departments found. Add the first one below.';
            } else {
                state.textContent = 'Departments already saved in the database:';
                list.innerHTML = existingDepartments.map(department => `
                    <li class="list-group-item px-1">
                        <span>${escapeHtml(department.name)}</span>
                    </li>
                `).join('');
            }
            updateDepartmentNameFeedback();
        } catch (error) {
            state.textContent = error.message || 'Departments could not be loaded.';
            existingDepartments = [];
        } finally {
            updateDepartmentNameFeedback();
        }
    }

    function updateDepartmentNameFeedback() {
        const name = document.getElementById('deptName').value.trim();
        const feedback = document.getElementById('deptNameFeedback');
        const createButton = document.querySelector('#addDeptForm button[type="submit"]');
        const existing = existingDepartments.find(department =>
            department.name.trim().toLocaleLowerCase() === name.toLocaleLowerCase()
        );

        if (existing) {
            feedback.textContent = 'This department already exists.';
            feedback.className = 'small mt-1 text-danger';
            createButton.disabled = true;
            return;
        }

        feedback.textContent = '';
        feedback.className = 'small mt-1';
        createButton.disabled = !name || !departmentsLoaded;
    }

    document.getElementById('deptName').addEventListener('input', updateDepartmentNameFeedback);
    document.getElementById('addDeptModal').addEventListener('show.bs.modal', loadExistingDepartments);

    document.getElementById('addDeptForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.currentTarget;
        const button = form.querySelector('button[type="submit"]');
        const name = document.getElementById('deptName').value.trim();
        const duplicate = existingDepartments.some(department =>
            department.name.trim().toLocaleLowerCase() === name.toLocaleLowerCase()
        );
        if (duplicate) {
            updateDepartmentNameFeedback();
            return;
        }

        button.disabled = true;
        try {
            const res = await apiFetch('/api/departments', {
                method: 'POST',
                body: JSON.stringify({ name })
            });
            const result = await res.json();
            if (!res.ok) {
                const nameError = result.errors?.name?.[0];
                throw new Error(nameError || result.message || 'Failed to create department.');
            }
            form.reset();
            await loadExistingDepartments();
            bootstrap.Modal.getInstance(document.getElementById('addDeptModal'))?.hide();
            if (typeof window.refreshDepartmentDropdowns === 'function') {
                await window.refreshDepartmentDropdowns();
            }
        } catch (error) {
            window.alert(error.message);
        } finally {
            updateDepartmentNameFeedback();
        }
    });
</script>