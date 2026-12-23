import homePage from "../pages/homePage";

// Express Checkout stops being available after the page was rendered: the route answers 404
// and the button shows a notice in the TWINT modal it shares with the payment (QR) content.
// The notice has no close handler of its own, so closing it must run none: neither a missing
// one (fresh page) nor the one a previous payment left behind (it cancels that payment).
describe("Express Checkout unavailable notice", () => {
  const modal = ".js-pseudo-modal .twint-modal"
  const notice = modal + " .alert-warning"
  const paymentContent = modal + " [data-twint-payment-status-refresh]"

  let errors: string[]

  const answerUnavailable = () => {
    cy.intercept("POST", "**/twint/express-checkout", {
      statusCode: 404,
      body: { completed: true, orderId: null, status: "NOT_FOUND" },
    }).as("unavailable")
  }

  const closeModal = () => {
    // Bootstrap ignores a hide during the show transition
    cy.get(modal + ".show").should("be.visible")
    cy.wait(1000)
    cy.get(modal + " .btn-close").click()
    cy.get(modal).should("not.exist")
  }

  beforeEach("Open the front store", () => {
    errors = []
    // support/e2e.ts keeps exceptions from failing a test, so collect them here
    cy.on("uncaught:exception", (err) => {
      errors.push(err.message)
      return false
    })
    cy.intercept("POST", "**/payment/cancel/**").as("cancel")

    cy.visit('/');
    cy.get(homePage.storeLogo).should("be.visible")
  })

  it('Closing the notice on a fresh page should not throw', () => {
    answerUnavailable()
    cy.get(homePage.twintExpressBtn).first().click()
    cy.wait("@unavailable")
    cy.get(notice).should("be.visible")

    closeModal()

    cy.wait(1000).then(() => {
      expect(errors.filter((message) => message.includes("onClosed"))).to.deep.equal([])
    })
    cy.get("@cancel.all").should("have.length", 0)
  })

  it('Closing the notice after a payment modal should not cancel that payment again', () => {
    // Keep the status poll "pending". A poll that is in flight while the payment modal closes
    // goes on polling, and cancels a second time by itself once it sees the pairing cancelled;
    // that is not the close handler under test and would make this count depend on timing.
    cy.intercept("GET", "**/payment/monitoring/**", { completed: false })

    // A real Express Checkout first: closing its modal cancels the pairing, once
    cy.get(homePage.twintExpressBtn).first().click()
    cy.get(paymentContent, { timeout: 60000 }).should("exist")
    closeModal()
    cy.wait("@cancel")
    cy.get("@cancel.all").should("have.length", 1)

    answerUnavailable()
    cy.get(homePage.twintExpressBtn).first().click()
    cy.wait("@unavailable")
    cy.get(notice).should("be.visible")

    closeModal()

    cy.wait(2000)
    cy.get("@cancel.all").should("have.length", 1)
  })
})
