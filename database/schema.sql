-- ClinicFlow Unified Database Schema (Multi-Tenant Architecture)

CREATE TABLE IF NOT EXISTS tenants (
    id VARCHAR(50) PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    code VARCHAR(50) UNIQUE NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'active',
    plan VARCHAR(50) NOT NULL DEFAULT 'standard',
    address TEXT,
    phone VARCHAR(50),
    email VARCHAR(255),
    timezone VARCHAR(50) DEFAULT 'Pacific/Fiji',
    locale VARCHAR(10) DEFAULT 'en_FJ',
    currency VARCHAR(10) DEFAULT 'FJD',
    branding TEXT,
    feature_flags TEXT,
    custom_fields TEXT,
    billing_info TEXT,
    storage_limit_mb INT DEFAULT 500,
    storage_provider VARCHAR(50) DEFAULT 'server',
    plan_price DECIMAL(10,2) DEFAULT 0.00,
    billing_cycle VARCHAR(50) DEFAULT 'monthly',
    next_renewal_date DATE,
    billing_email VARCHAR(191),
    nuvis_erp_client_id VARCHAR(100),
    subscription_status VARCHAR(50) DEFAULT 'active',
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS doctors (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    specialty VARCHAR(255) NOT NULL,
    email VARCHAR(255) UNIQUE,
    password_hash VARCHAR(255),
    role VARCHAR(50) DEFAULT 'Doctor',
    color VARCHAR(20) DEFAULT '#10B981',
    dot_color_class VARCHAR(50) DEFAULT 'bg-emerald-500',
    avatar TEXT,
    prc_number VARCHAR(100),
    ptr_number VARCHAR(100),
    esignature TEXT,
    digital_stamp TEXT,
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS user_tenants (
    id VARCHAR(50) PRIMARY KEY,
    user_id VARCHAR(50) NOT NULL,
    tenant_id VARCHAR(50) NOT NULL,
    role VARCHAR(50) NOT NULL DEFAULT 'practitioner',
    permissions TEXT,
    is_default TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES doctors(id) ON DELETE CASCADE,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT uk_user_tenant UNIQUE (user_id, tenant_id)
);

CREATE TABLE IF NOT EXISTS clinic_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS tenant_settings (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    setting_key VARCHAR(100) NOT NULL,
    setting_value TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT uk_tenant_setting UNIQUE (tenant_id, setting_key)
);

CREATE TABLE IF NOT EXISTS patients (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    mrn VARCHAR(50) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    dob DATE NOT NULL,
    age INT NOT NULL,
    gender VARCHAR(20) NOT NULL,
    phone VARCHAR(50),
    email VARCHAR(255),
    address TEXT,
    emergency_contact_name VARCHAR(255),
    emergency_contact_relationship VARCHAR(100),
    emergency_contact_phone VARCHAR(50),
    insurance_provider VARCHAR(255),
    insurance_policy_number VARCHAR(100),
    insurance_group_number VARCHAR(100),
    known_allergies TEXT,
    blood_group VARCHAR(10),
    chronic_conditions TEXT,
    clinical_notes TEXT,
    avatar TEXT,
    initials VARCHAR(10),
    referral_source_id VARCHAR(50) NULL,
    referral_contact_id VARCHAR(50) NULL,
    registration_date DATE NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT uk_tenant_mrn UNIQUE (tenant_id, mrn)
);

CREATE INDEX idx_patients_tenant ON patients(tenant_id);

-- Patient identity documents (social welfare ID, NHN, BRN, voter ID, driving licence...)
CREATE TABLE IF NOT EXISTS patient_identifiers (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    id_type VARCHAR(60) NOT NULL,
    id_number VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);
CREATE INDEX idx_patient_ids_number ON patient_identifiers(tenant_id, id_number);
CREATE INDEX idx_patient_ids_patient ON patient_identifiers(patient_id);


CREATE TABLE IF NOT EXISTS appointments (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    patient_name VARCHAR(255) NOT NULL,
    patient_mrn VARCHAR(50) NOT NULL,
    patient_avatar TEXT,
    patient_initials VARCHAR(10),
    doctor_id VARCHAR(50) NOT NULL,
    doctor_name VARCHAR(255) NOT NULL,
    appointment_date DATE NOT NULL,
    time VARCHAR(50) NOT NULL,
    end_time VARCHAR(50),
    time_slot VARCHAR(100) NOT NULL,
    type VARCHAR(100) NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'Scheduled',
    room VARCHAR(50),
    notes TEXT,
    is_urgent TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE
);

CREATE INDEX idx_appointments_tenant ON appointments(tenant_id);
CREATE INDEX idx_appointments_date ON appointments(tenant_id, appointment_date);
CREATE INDEX idx_appointments_patient ON appointments(tenant_id, patient_id);
CREATE INDEX idx_appointments_doctor ON appointments(tenant_id, doctor_id);
CREATE INDEX idx_appointments_status ON appointments(tenant_id, status);

CREATE TABLE IF NOT EXISTS queue (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    patient_name VARCHAR(255) NOT NULL,
    mrn VARCHAR(50) NOT NULL,
    time VARCHAR(50) NOT NULL,
    doctor_name VARCHAR(255) NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'Waiting',
    room VARCHAR(50),
    check_in_time VARCHAR(50),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE INDEX idx_queue_tenant ON queue(tenant_id);
CREATE INDEX idx_queue_status ON queue(tenant_id, status);
CREATE INDEX idx_queue_patient ON queue(tenant_id, patient_id);

CREATE TABLE IF NOT EXISTS vitals (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    blood_pressure VARCHAR(50) DEFAULT '120/80',
    heart_rate INT DEFAULT 72,
    temperature DECIMAL(4,1) DEFAULT 98.6,
    weight INT DEFAULT 145,
    height INT DEFAULT 66,
    bmi DECIMAL(4,1) DEFAULT 23.4,
    oxygen_sat INT DEFAULT 99,
    respiratory_rate INT DEFAULT 16,
    sugar VARCHAR(50) DEFAULT '95 mg/dL',
    heart_rhythm VARCHAR(50) DEFAULT 'Regular',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE INDEX idx_vitals_tenant_patient ON vitals(tenant_id, patient_id);

CREATE TABLE IF NOT EXISTS soap_notes (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    subjective TEXT,
    objective TEXT,
    assessment_codes TEXT,
    plan TEXT,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE INDEX idx_soap_tenant_patient ON soap_notes(tenant_id, patient_id);

CREATE TABLE IF NOT EXISTS prescriptions (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    visit_id VARCHAR(100),
    medication_name VARCHAR(255) NOT NULL,
    dosage VARCHAR(100) NOT NULL,
    frequency VARCHAR(100) NOT NULL,
    duration VARCHAR(100),
    instructions TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE INDEX idx_prescriptions_tenant_patient ON prescriptions(tenant_id, patient_id);

CREATE TABLE IF NOT EXISTS past_visits (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    visit_id VARCHAR(100),
    visit_date VARCHAR(50) NOT NULL,
    title VARCHAR(255) NOT NULL,
    summary TEXT,
    doctor_name VARCHAR(255) NOT NULL,
    vitals TEXT,
    prescriptions TEXT,
    soap_notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE INDEX idx_past_visits_tenant_patient ON past_visits(tenant_id, patient_id);

CREATE TABLE IF NOT EXISTS activities (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    type VARCHAR(50) NOT NULL,
    title VARCHAR(255) NOT NULL,
    detail VARCHAR(255) NOT NULL,
    timestamp VARCHAR(50) NOT NULL,
    badge_type VARCHAR(20) DEFAULT 'blue',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS invoices (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    invoice_number VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50),
    patient_name VARCHAR(255) NOT NULL,
    patient_mrn VARCHAR(50) NOT NULL,
    service_date DATE NOT NULL,
    due_date DATE NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    insurance_covered DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    patient_owed DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    services TEXT,

    invoice_type VARCHAR(20) NOT NULL DEFAULT 'Normal',
    transaction_type VARCHAR(20) NOT NULL DEFAULT 'Sale',
    cashier VARCHAR(100) DEFAULT 'Admin',
    ref_no VARCHAR(100),

    total_tax DECIMAL(10,2) DEFAULT 0.00,
    payment_methods TEXT,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT uk_tenant_invoice_num UNIQUE (tenant_id, invoice_number)
);

CREATE INDEX idx_invoices_tenant_mrn ON invoices(tenant_id, patient_mrn);
CREATE INDEX idx_invoices_tenant_status ON invoices(tenant_id, status);
CREATE INDEX idx_invoices_tenant_type ON invoices(tenant_id, invoice_type, transaction_type);

CREATE TABLE IF NOT EXISTS invoice_items (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    invoice_id VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    gtin VARCHAR(50),
    unit_price DECIMAL(10,2) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    total_price DECIMAL(10,2) NOT NULL,
    tax_label VARCHAR(10) NOT NULL DEFAULT 'A',
    tax_rate DECIMAL(5,2) NOT NULL DEFAULT 15.00,
    tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
);

CREATE INDEX idx_invoice_items_tenant_inv ON invoice_items(tenant_id, invoice_id);


CREATE TABLE IF NOT EXISTS inventory (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    sku VARCHAR(100) NOT NULL,
    category VARCHAR(100) NOT NULL,
    current_stock INT NOT NULL DEFAULT 0,
    min_threshold INT NOT NULL DEFAULT 10,
    unit VARCHAR(50) NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'In Stock',
    last_restocked DATE NOT NULL,
    cost_price DECIMAL(10,2) DEFAULT 0.00,
    unit_price DECIMAL(10,2) DEFAULT 0.00,
    batch_number VARCHAR(100),
    expiry_date DATE,
    is_active TINYINT(1) DEFAULT 1,
    tax_code VARCHAR(10) DEFAULT 'A',
    custom_fields TEXT,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT uk_tenant_sku UNIQUE (tenant_id, sku)
);

CREATE INDEX idx_inventory_tenant_sku ON inventory(tenant_id, sku);
CREATE INDEX idx_inventory_tenant_active ON inventory(tenant_id, is_active);

CREATE TABLE IF NOT EXISTS inventory_logs (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    inventory_id VARCHAR(50) NOT NULL,
    change_amount INT NOT NULL,
    previous_stock INT NOT NULL,
    new_stock INT NOT NULL,
    type VARCHAR(50) NOT NULL,
    supplier VARCHAR(255),
    unit_cost DECIMAL(10,2) DEFAULT 0.00,
    notes TEXT,
    created_by VARCHAR(255) DEFAULT 'System',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (inventory_id) REFERENCES inventory(id) ON DELETE CASCADE
);

CREATE INDEX idx_inventory_logs_tenant_item ON inventory_logs(tenant_id, inventory_id);

CREATE TABLE IF NOT EXISTS medical_certificates (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    certificate_number VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    visit_id VARCHAR(50),
    issue_date DATE NOT NULL,
    diagnosis TEXT NOT NULL,
    fitness_status VARCHAR(100) NOT NULL,
    fit_status_details TEXT,
    recommendations TEXT,
    doctor_name VARCHAR(255) NOT NULL,
    prc_number VARCHAR(100),
    ptr_number VARCHAR(100),
    problem_category VARCHAR(500) NULL,
    illness_from DATE NULL,
    resume_on DATE NULL,
    review_on DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
    CONSTRAINT uk_tenant_cert_num UNIQUE (tenant_id, certificate_number)
);

CREATE INDEX idx_medcert_tenant_patient ON medical_certificates(tenant_id, patient_id);

-- Contacts directory (referrers, specialists, hospitals, labs, employers)
CREATE TABLE IF NOT EXISTS contacts (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    type VARCHAR(40) NOT NULL DEFAULT 'Other',
    organisation VARCHAR(255) NULL,
    phone VARCHAR(60) NULL,
    email VARCHAR(255) NULL,
    address TEXT NULL,
    notes TEXT NULL,
    is_archived TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE INDEX idx_contacts_tenant ON contacts(tenant_id, is_archived, name);

-- How patients heard about the clinic (clinic-managed list)
CREATE TABLE IF NOT EXISTS referral_sources (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    name VARCHAR(120) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE INDEX idx_refsrc_tenant ON referral_sources(tenant_id, sort_order);

-- Clinic letter templates with {{merge}} fields
CREATE TABLE IF NOT EXISTS letter_templates (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    name VARCHAR(160) NOT NULL,
    subject VARCHAR(255) NULL,
    body TEXT NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE INDEX idx_lettpl_tenant ON letter_templates(tenant_id, sort_order);

-- Letters written from a patient's chart
CREATE TABLE IF NOT EXISTS letters (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    template_id VARCHAR(50) NULL,
    contact_id VARCHAR(50) NULL,
    subject VARCHAR(255) NULL,
    body TEXT NOT NULL,
    doctor_id VARCHAR(50) NULL,
    doctor_name VARCHAR(255) NULL,
    emailed_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE INDEX idx_letters_tenant_patient ON letters(tenant_id, patient_id);

CREATE TABLE IF NOT EXISTS lab_orders (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    order_type VARCHAR(50) NOT NULL DEFAULT 'Lab',
    test_name VARCHAR(255) NOT NULL,
    category VARCHAR(100) DEFAULT 'General',
    status VARCHAR(50) NOT NULL DEFAULT 'Ordered',
    is_abnormal TINYINT(1) DEFAULT 0,
    results TEXT,
    result_file_id VARCHAR(64),
    result_file_path VARCHAR(512),
    ordered_by VARCHAR(255) DEFAULT 'Doctor',
    clinical_notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

CREATE INDEX idx_lab_orders_tenant_patient ON lab_orders(tenant_id, patient_id);

CREATE TABLE IF NOT EXISTS lab_order_items (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    lab_order_id VARCHAR(50) NOT NULL,
    test_name VARCHAR(255) NOT NULL,
    category VARCHAR(100) DEFAULT 'General',
    instructions TEXT,
    status VARCHAR(50) NOT NULL DEFAULT 'Ordered',
    is_abnormal TINYINT(1) DEFAULT 0,
    results TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (lab_order_id) REFERENCES lab_orders(id) ON DELETE CASCADE
);

CREATE INDEX idx_lab_order_items_tenant_order ON lab_order_items(tenant_id, lab_order_id);

CREATE TABLE IF NOT EXISTS audit_logs (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    user_id VARCHAR(50),
    user_name VARCHAR(100),
    user_role VARCHAR(50),
    patient_id VARCHAR(50) DEFAULT NULL,
    action VARCHAR(100),
    details TEXT,
    ip_address VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE INDEX idx_audit_logs_tenant ON audit_logs(tenant_id, created_at);

CREATE TABLE IF NOT EXISTS password_resets (
    id VARCHAR(50) PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    otp VARCHAR(10) NOT NULL,
    expires_at DATETIME NOT NULL,
    used TINYINT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_password_resets_email ON password_resets(email);

CREATE TABLE IF NOT EXISTS prescription_verifications (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NOT NULL,
    visit_id VARCHAR(100),
    verification_token VARCHAR(100) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_rx_verifications_token ON prescription_verifications(verification_token);
CREATE INDEX idx_rx_verifications_pv ON prescription_verifications(patient_id, visit_id);

CREATE TABLE IF NOT EXISTS uploaded_files (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    patient_id VARCHAR(50) NULL,
    file_name VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(500) NULL,
    storage_provider VARCHAR(50) NOT NULL DEFAULT 'server',
    file_size BIGINT UNSIGNED DEFAULT 0,
    file_type VARCHAR(100) NULL,
    external_id VARCHAR(255) NULL,
    external_url TEXT NULL,
    uploaded_by VARCHAR(100) NULL,
    category VARCHAR(100) DEFAULT 'General',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE INDEX idx_uploaded_files_tenant ON uploaded_files(tenant_id);
CREATE INDEX idx_uploaded_files_patient ON uploaded_files(patient_id);
CREATE INDEX idx_uploaded_files_provider ON uploaded_files(storage_provider);

CREATE TABLE IF NOT EXISTS email_logs (
    id VARCHAR(64) PRIMARY KEY,
    tenant_id VARCHAR(64) NOT NULL DEFAULT 'default-clinic',
    recipient VARCHAR(255) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    document_type VARCHAR(64) DEFAULT 'general',
    document_id VARCHAR(64) NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'Pending',
    error_message TEXT NULL,
    sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);

CREATE INDEX idx_email_logs_tenant ON email_logs(tenant_id);
CREATE INDEX idx_email_logs_status ON email_logs(status);

-- ============================================================================
-- Multi-location, subscription billing history, feature wish board, and
-- developer broadcast alerts (added 2026-11-01).
-- ============================================================================

CREATE TABLE IF NOT EXISTS clinic_locations (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    name VARCHAR(255) NOT NULL,
    code VARCHAR(50) NOT NULL,
    address TEXT,
    phone VARCHAR(50),
    email VARCHAR(255),
    timezone VARCHAR(50) DEFAULT 'Pacific/Fiji',
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT uk_location_tenant_code UNIQUE (tenant_id, code)
);
CREATE INDEX idx_locations_tenant ON clinic_locations(tenant_id);

CREATE TABLE IF NOT EXISTS subscription_payments (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    currency VARCHAR(10) NOT NULL DEFAULT 'FJD',
    plan VARCHAR(50),
    billing_cycle VARCHAR(50) DEFAULT 'monthly',
    period_start DATE,
    period_end DATE,
    status VARCHAR(30) NOT NULL DEFAULT 'paid',
    method VARCHAR(50),
    reference VARCHAR(191),
    invoice_no VARCHAR(100),
    paid_at DATETIME NULL,
    notes TEXT,
    recorded_by VARCHAR(50),
    recorded_by_name VARCHAR(191),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);
CREATE INDEX idx_subpay_tenant ON subscription_payments(tenant_id);
CREATE INDEX idx_subpay_status ON subscription_payments(tenant_id, status);

CREATE TABLE IF NOT EXISTS feature_wishes (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    created_by VARCHAR(50),
    created_by_name VARCHAR(191),
    title VARCHAR(255) NOT NULL,
    description TEXT,
    category VARCHAR(50) DEFAULT 'general',
    clinic_priority VARCHAR(20) DEFAULT 'medium',
    status VARCHAR(30) NOT NULL DEFAULT 'submitted',
    dev_notes TEXT,
    target_date DATE NULL,
    started_at DATETIME NULL,
    shipped_at DATETIME NULL,
    vote_count INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);
CREATE INDEX idx_wishes_tenant ON feature_wishes(tenant_id);
CREATE INDEX idx_wishes_status ON feature_wishes(status);

CREATE TABLE IF NOT EXISTS feature_wish_comments (
    id VARCHAR(50) PRIMARY KEY,
    wish_id VARCHAR(50) NOT NULL,
    author_id VARCHAR(50),
    author_name VARCHAR(191),
    author_role VARCHAR(50),
    is_developer TINYINT(1) NOT NULL DEFAULT 0,
    body TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (wish_id) REFERENCES feature_wishes(id) ON DELETE CASCADE
);
CREATE INDEX idx_wishcomments_wish ON feature_wish_comments(wish_id);

CREATE TABLE IF NOT EXISTS developer_alerts (
    id VARCHAR(50) PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    body TEXT,
    severity VARCHAR(20) NOT NULL DEFAULT 'info',
    audience VARCHAR(20) NOT NULL DEFAULT 'all',
    target_tenant_id VARCHAR(50) NULL,
    target_role VARCHAR(50) NULL,
    link_url VARCHAR(255) NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by VARCHAR(50),
    created_by_name VARCHAR(191),
    published_at DATETIME NULL,
    expires_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_alerts_active ON developer_alerts(is_active);

CREATE TABLE IF NOT EXISTS developer_alert_reads (
    id VARCHAR(50) PRIMARY KEY,
    alert_id VARCHAR(50) NOT NULL,
    user_id VARCHAR(50) NOT NULL,
    read_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uk_alert_user UNIQUE (alert_id, user_id)
);

-- NuvisERPX subscription invoices + sync log (added 2026-11-01)
CREATE TABLE IF NOT EXISTS tenant_invoices (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    erp_invoice_id VARCHAR(100),
    invoice_number VARCHAR(100),
    amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    paid_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    currency VARCHAR(10) NOT NULL DEFAULT 'FJD',
    status VARCHAR(30) NOT NULL DEFAULT 'issued',
    description VARCHAR(255),
    period_start DATE NULL,
    period_end DATE NULL,
    issue_date DATE NULL,
    due_date DATE NULL,
    pdf_url VARCHAR(500) NULL,
    erp_reference VARCHAR(191) NULL,
    reconciled_at DATETIME NULL,
    synced_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT uk_tinv_erp UNIQUE (erp_invoice_id)
);
CREATE INDEX idx_tinv_tenant ON tenant_invoices(tenant_id);
CREATE INDEX idx_tinv_status ON tenant_invoices(status);

CREATE TABLE IF NOT EXISTS erp_sync_logs (
    id VARCHAR(50) PRIMARY KEY,
    direction VARCHAR(10) NOT NULL DEFAULT 'in',
    event VARCHAR(100),
    tenant_id VARCHAR(50) NULL,
    erp_invoice_id VARCHAR(100) NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'ok',
    message VARCHAR(500),
    payload MEDIUMTEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX idx_erplog_created ON erp_sync_logs(created_at);

-- Monitoring incident log (added 2026-11-01)
CREATE TABLE IF NOT EXISTS monitoring_incidents (
    id VARCHAR(50) PRIMARY KEY,
    incident_key VARCHAR(191) NOT NULL,
    severity VARCHAR(20) NOT NULL DEFAULT 'warning',
    scope VARCHAR(30) NOT NULL DEFAULT 'system',
    tenant_id VARCHAR(50) NULL,
    title VARCHAR(255) NOT NULL,
    detail TEXT,
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    notified TINYINT(1) NOT NULL DEFAULT 0,
    notified_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    resolved_at DATETIME NULL
);
CREATE INDEX idx_mon_key ON monitoring_incidents(incident_key, status);

-- Data import batches: who imported what, when, and the rows that were skipped (added 2026-12-31)
CREATE TABLE IF NOT EXISTS import_batches (
    id VARCHAR(50) PRIMARY KEY,
    tenant_id VARCHAR(50) NOT NULL,
    kind VARCHAR(30) NOT NULL DEFAULT 'patients',
    filename VARCHAR(255) NULL,
    user_id VARCHAR(50) NULL,
    user_name VARCHAR(100) NULL,
    mode VARCHAR(10) NOT NULL DEFAULT 'skip',
    total_rows INT NOT NULL DEFAULT 0,
    created_count INT NOT NULL DEFAULT 0,
    updated_count INT NOT NULL DEFAULT 0,
    skipped_count INT NOT NULL DEFAULT 0,
    skipped_rows MEDIUMTEXT NULL,
    headers TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
);
CREATE INDEX idx_import_batches_tenant ON import_batches(tenant_id, created_at);
