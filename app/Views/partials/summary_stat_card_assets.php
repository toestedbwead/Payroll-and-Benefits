<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
<style>
    .summary-stat-card {
        min-height: 130px;
        background-color: var(--summary-stat-background);
        border: 0;
        color: #fff;
    }

    .summary-stat-card-content {
        flex: 1 1 auto;
        min-width: 0;
    }

    .summary-stat-card-label {
        font-size: 12px;
        line-height: 1.2;
    }

    .summary-stat-card-value {
        font-size: 30px;
        line-height: 1.1;
        font-weight: 700;
        letter-spacing: -0.025em;
    }

    .summary-stat-card-description {
        font-size: 13px;
        line-height: 1.25;
    }

    .summary-stat-card-icon-column {
        flex: 0 0 2.5rem;
    }

    .summary-stat-card-icon {
        color: #fff;
        font-size: 40px;
        opacity: 0.3;
    }

    .summary-stat-card-footer {
        background-color: var(--summary-stat-footer-color);
        border-color: transparent;
        color: #fff;
        transition: background-color 0.15s ease-in-out;
    }

    .summary-stat-card-footer:hover,
    .summary-stat-card-footer:focus-within {
        background-color: var(--summary-stat-footer-hover-color);
    }

    .summary-stat-card-footer a {
        color: #fff !important;
        text-decoration: none;
    }
</style>
