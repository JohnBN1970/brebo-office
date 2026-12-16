(() => {
    const rowSelector = ".calc-collapsible-line";
    let selected = null;
    let pending = false;
    const editLink = row => row.querySelector("a[href*='edit_line_id=']");
    const gridForm = () => document.querySelector("#calc-inline-edit, #calc-inline-new");
    const overview = () => {
        const url = new URL(gridForm().action);
        url.searchParams.set("draft_id", gridForm().elements.draft_id.value);
        return url;
    };

    async function refresh(url, body) {
        if (pending) return;
        pending = true;
        const main = document.querySelector("#calc-workbench").closest("main");
        main.inert = true;
        try {
            const response = await fetch(url, {
                method: body ? "POST" : "GET",
                headers: {"X-Calc-Grid": "1"},
                body
            });
            const html = await response.text();
            if (!response.ok) {
                if(response.status===409)throw new Error("De calculatie is intussen gewijzigd. Je invoer is behouden. Open de actuele calculatie en controleer de wijzigingen voordat je opnieuw opslaat.");
                throw new Error(html.includes("<") ? "De server kon de regel niet verwerken. Controleer je rechten en invoer." : html);
            }
            const next = new DOMParser().parseFromString(html, "text/html").querySelector("#calc-workbench")?.closest("main");
            if (!next) throw new Error("Open de calculatie opnieuw om de actuele status te controleren.");
            next.querySelectorAll("script").forEach(script => script.remove());
            main.replaceChildren(...next.childNodes);
            selected = null;
            bindCalcWorkbench();
            bindCalcDetails();
            bindCalcRecipes();
            main.inert = false;
            main.querySelector("[form='calc-inline-edit'][name='description']")?.focus();
        } catch (error) {
            const status=main.querySelector("#calc-grid-status");
            if(status){status.hidden=false;status.textContent=error.message;status.setAttribute("role","alert");status.scrollIntoView({block:"nearest"});}
            else window.alert(error.message);
        } finally {
            main.inert = false;
            pending = false;
        }
    }

    function remove(row) {
        if (!window.confirm("Deze calculatieregel verwijderen?")) return;
        const form = gridForm();
        const body = new URLSearchParams({
            action: "delete_line", confirmed: "1", reason: "Calculatieregel verwijderd",
            csrf: form.elements.csrf.value, draft_id: form.elements.draft_id.value,
            expected_revision: form.elements.expected_revision.value,
            line_id: new URL(editLink(row).href).searchParams.get("edit_line_id")
        });
        refresh(form.action, body);
    }

    document.addEventListener("click", event => {
        const row = event.target.closest(rowSelector);
        if (!row) return;
        selected?.removeAttribute("aria-current");
        selected = row;
        row.setAttribute("aria-current", "true");
        if (!event.target.closest("button,a,input,select")) row.focus();
        if (event.target.closest(".calc-delete")) remove(row);
    });
    document.addEventListener("dblclick", event => {
        const row = event.target.closest(rowSelector);
        if (row && !event.target.closest("button,a,input,select")) refresh(editLink(row).href);
    });
    document.addEventListener("keydown", event => {
        if (event.key === "Escape" && gridForm()?.id === "calc-inline-edit") {
            event.preventDefault();
            refresh(overview());
        } else if (event.key === "Enter" && event.target.form === gridForm() && event.target.matches("input,select")) {
            event.preventDefault();
            gridForm().requestSubmit();
        } else if (event.key === "Delete" && event.target.matches(rowSelector)) {
            event.preventDefault();
            remove(event.target);
        }
    });
    document.addEventListener("submit", event => {
        if (event.defaultPrevented || !event.target.matches("#calc-inline-edit,#calc-inline-new")) return;
        event.preventDefault();
        refresh(event.target.action, new URLSearchParams(new FormData(event.target)));
    });
})();
