package com.eis.pdf;

import com.google.gson.JsonArray;
import com.google.gson.JsonObject;
import org.junit.jupiter.api.Test;
import static org.junit.jupiter.api.Assertions.*;

class WorkflowDutyTest {
    private JsonObject field(boolean review, boolean sign, boolean approve) {
        JsonObject field = new JsonObject();
        field.addProperty("reviewAction", review);
        field.addProperty("signAction", sign);
        field.addProperty("approveAction", approve);
        return field;
    }
    @Test void reviewDecisionAppliesAcrossPagesOfTheSameDuty() {
        JsonArray assigned = new JsonArray(); assigned.add(field(true, false, false));
        JsonObject anotherPage = field(true, false, false); anotherPage.addProperty("page", 18);
        assertTrue(new PdfManagerServlet().matchesWorkflowDuty(anotherPage, assigned));
        assertFalse(new PdfManagerServlet().matchesWorkflowDuty(field(true, true, false), assigned));
        assertFalse(new PdfManagerServlet().matchesWorkflowDuty(field(true, true, true), assigned));
    }
    @Test void nestedAndFlatActionFlagsMatch() {
        JsonObject nested = new JsonObject(), actions = new JsonObject();
        actions.addProperty("review", true); actions.addProperty("sign", true); actions.addProperty("approve", false);
        nested.add("actions", actions);
        JsonArray assigned = new JsonArray(); assigned.add(field(true, true, false));
        assertTrue(new PdfManagerServlet().matchesWorkflowDuty(nested, assigned));
    }
}
