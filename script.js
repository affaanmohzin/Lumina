document.addEventListener('DOMContentLoaded', () => {
    /* Dark mode removed: Lumina is always light. */
    document.documentElement.dataset.theme = 'light';

    const printButton = document.getElementById('print-button');
    if (printButton) printButton.addEventListener('click', () => window.print());
    document.querySelectorAll('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));

    /* Press "/" anywhere (outside a field) to jump to student search */
    document.addEventListener('keydown', (event) => {
        const tag = (document.activeElement || {}).tagName;
        if (event.key === '/' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(tag)) {
            const search = document.getElementById('global-search');
            if (search) { event.preventDefault(); search.focus(); search.select(); }
        }
    });

    document.querySelectorAll('[data-password-toggle]').forEach((toggle) => {
        toggle.addEventListener('click', () => {
            const input = document.getElementById('password');
            if (!input) return;
            const isVisible = input.type === 'text';
            input.type = isVisible ? 'password' : 'text';
            toggle.setAttribute('aria-pressed', String(!isVisible));
            toggle.setAttribute('aria-label', isVisible ? 'Show password' : 'Hide password');
        });
    });

    /* Password strength meter */
    const strengthInput = document.querySelector('[data-password-strength]');
    if (strengthInput) {
        const bar = document.getElementById('strength-bar');
        const label = document.getElementById('strength-label');
        strengthInput.addEventListener('input', () => {
            const value = strengthInput.value;
            let score = 0;
            if (value.length >= 10) score++;
            if (value.length >= 14) score++;
            if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
            if (/\d/.test(value)) score++;
            if (/[^A-Za-z0-9]/.test(value)) score++;
            const names = ['Too weak', 'Weak', 'Okay', 'Good', 'Strong', 'Excellent'];
            if (bar) { bar.style.width = (score * 20) + '%'; bar.dataset.score = String(score); }
            if (label) label.textContent = value ? 'Password strength: ' + names[score] : 'Password strength';
        });
    }

    document.querySelectorAll('[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm)) event.preventDefault();
        });
    });

    /* Prevent double-submits on save buttons */
    document.querySelectorAll('form[method="post"]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            form.querySelectorAll('button[type="submit"]').forEach((button) => {
                setTimeout(() => { button.disabled = true; }, 0);
            });
        });
    });

    const resetDialog = document.getElementById('reset-dialog');
    if (resetDialog) {
        const teacherId = document.getElementById('reset-teacher-id');
        const teacherName = document.getElementById('reset-teacher-name');
        const newPassword = document.getElementById('new-password');
        document.querySelectorAll('[data-reset-open]').forEach((button) => {
            button.addEventListener('click', () => {
                teacherId.value = button.dataset.teacherId;
                teacherName.textContent = button.dataset.teacherName;
                newPassword.value = '';
                resetDialog.showModal();
                newPassword.focus();
            });
        });
        document.querySelectorAll('[data-reset-close]').forEach((button) => {
            button.addEventListener('click', () => resetDialog.close());
        });
    }

    /* Edit student dialog */
    const editDialog = document.getElementById('edit-student-dialog');
    if (editDialog) {
        const fields = {
            studentId: document.getElementById('edit-student-id'),
            fullName: document.getElementById('edit-full-name'),
            className: document.getElementById('edit-class-name'),
            section: document.getElementById('edit-section'),
            dateOfBirth: document.getElementById('edit-dob'),
            guardianName: document.getElementById('edit-guardian-name'),
            guardianPhone: document.getElementById('edit-guardian-phone'),
        };
        document.querySelectorAll('[data-edit-open]').forEach((button) => {
            button.addEventListener('click', () => {
                fields.studentId.value = button.dataset.studentId;
                fields.fullName.value = button.dataset.fullName;
                fields.className.value = button.dataset.className;
                fields.section.value = button.dataset.section;
                fields.dateOfBirth.value = button.dataset.dateOfBirth;
                fields.guardianName.value = button.dataset.guardianName;
                fields.guardianPhone.value = button.dataset.guardianPhone;
                editDialog.showModal();
                fields.fullName.focus();
            });
        });
        document.querySelectorAll('[data-edit-close]').forEach((button) => {
            button.addEventListener('click', () => editDialog.close());
        });
    }

/* Print receipt / report card */
    ['print-receipt', 'print-report'].forEach((id) => {
        const button = document.getElementById(id);
        if (button) button.addEventListener('click', () => window.print());
    });

    /* Record fee payment dialog */
    const payDialog = document.getElementById('pay-dialog');
    if (payDialog) {
        const invoiceId = document.getElementById('pay-invoice-id');
        const amount = document.getElementById('pay-amount');
        const summary = document.getElementById('pay-summary');
        document.querySelectorAll('[data-pay-open]').forEach((button) => {
            button.addEventListener('click', () => {
                invoiceId.value = button.dataset.invoiceId;
                amount.value = button.dataset.balance;
                amount.max = button.dataset.balance;
                summary.textContent = button.dataset.student + ' — ' + button.dataset.title
                    + '. Remaining balance: Rs ' + Number(button.dataset.balance).toLocaleString('en-PK') + '.';
                payDialog.showModal();
                amount.focus();
                amount.select();
            });
        });
        document.querySelectorAll('[data-pay-close]').forEach((button) => {
            button.addEventListener('click', () => payDialog.close());
        });
    }

    const childPicker = document.getElementById('child-picker-select');
    if (childPicker) childPicker.addEventListener('change', () => childPicker.form.submit());

/* Parent portal account dialog */
    const parentDialog = document.getElementById('parent-dialog');
    if (parentDialog) {
        const studentId = document.getElementById('parent-student-id');
        const studentName = document.getElementById('parent-student-name');
        document.querySelectorAll('[data-parent-open]').forEach((button) => {
            button.addEventListener('click', () => {
                studentId.value = button.dataset.studentId;
                studentName.textContent = button.dataset.studentName;
                parentDialog.showModal();
            });
        });
        document.querySelectorAll('[data-parent-close]').forEach((button) => {
            button.addEventListener('click', () => parentDialog.close());
        });
    }

/* Student login dialog */
    const studentAccountDialog = document.getElementById('student-account-dialog');
    if (studentAccountDialog) {
        document.querySelectorAll('[data-student-account-open]').forEach((button) => {
            button.addEventListener('click', () => {
                document.getElementById('student-account-id').value = button.dataset.studentId;
                document.getElementById('student-account-name').textContent = button.dataset.studentName;
                studentAccountDialog.showModal();
            });
        });
        document.querySelectorAll('[data-student-account-close]').forEach((button) => {
            button.addEventListener('click', () => studentAccountDialog.close());
        });
    }

    /* Attendance helpers */
    const markAll = document.getElementById('mark-all-present');
    if (markAll) {
        markAll.addEventListener('click', () => {
            document.querySelectorAll('.status-select').forEach((select) => {
                select.value = 'present';
                select.dataset.status = 'present';
            });
        });
    }
    document.querySelectorAll('.status-select').forEach((select) => {
        select.dataset.status = select.value;
        select.addEventListener('change', () => { select.dataset.status = select.value; });
    });
});
