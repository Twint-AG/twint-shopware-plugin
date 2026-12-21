import homePage from "../pages/homePage";

// The monitoring route answers 404 for a pairing that is not (or no longer) the shopper's, and
// the storefront then closes the TWINT modal. Every Express payment on the page shares that
// modal, and Shopware shows it with a delay, so the close must neither hit the modal of a later
// payment nor get lost while the modal is still opening.
// The three TWINT routes are stubbed: the tests need exact timing, not a TWINT pairing.
describe("Express Checkout pairing answers 404", () => {
  const modal = ".js-pseudo-modal .twint-modal"
  const paymentContent = modal + " [data-twint-payment-status-refresh]"
  const notFound = {
    statusCode: 404,
    body: { completed: true, orderId: null, status: "NOT_FOUND" },
  }

  let errors: string[]

  // Each click on the Express button gets the payment content of the next pairing hash
  const stubExpressCheckout = (hashes: string[]) => {
    let call = 0
    cy.intercept("POST", "**/twint/express-checkout", (req) => {
      const options = JSON.stringify({ pairingHash: hashes[call++], expressCheckout: true })
      req.reply({
        success: true,
        content: `<div data-twint-payment-status-refresh data-twint-payment-status-refresh-options='${options}'>QR</div>`,
      })
    })
  }

  const waitUntilShown = () => {
    // Bootstrap ignores a hide during the show transition
    cy.get(modal + ".show").should("be.visible")
    cy.wait(1000)
  }

  beforeEach("Open the front store", () => {
    errors = []
    // support/e2e.ts keeps exceptions from failing a test, so collect them here
    cy.on("uncaught:exception", (err) => {
      errors.push(err.message)
      return false
    })

    cy.visit('/');
    cy.get(homePage.storeLogo).should("be.visible")
  })

  it('A late 404 for a closed payment should not close and cancel the next payment', { defaultCommandTimeout: 20000 }, () => {
    stubExpressCheckout(["pairing-a", "pairing-b"])

    // The poll of payment A stays in flight until the test answers it
    let answerPollA: () => void
    const pollAHeld = new Promise<void>((resolve) => {
      answerPollA = resolve
    })
    cy.intercept("GET", "**/payment/monitoring/pairing-a", async (req) => {
      await pollAHeld
      req.reply(notFound)
    }).as("pollA")
    cy.intercept("GET", "**/payment/monitoring/pairing-b", { completed: false })
    cy.intercept("POST", "**/payment/cancel/pairing-a", { success: true }).as("cancelA")
    cy.intercept("POST", "**/payment/cancel/pairing-b", { success: true }).as("cancelB")

    // Payment A: close its modal while the poll is in flight
    cy.get(homePage.twintExpressBtn).first().click()
    cy.get(paymentContent).should("exist")
    waitUntilShown()
    cy.get(modal + " .btn-close").click()
    cy.get(modal).should("not.exist")
    cy.wait("@cancelA")

    // Payment B is on screen when the poll of A is answered
    cy.get(homePage.twintExpressBtn).first().click()
    cy.get(paymentContent).should("exist")
    waitUntilShown()
    cy.then(() => answerPollA())
    cy.wait("@pollA")

    cy.wait(2000)
    cy.get("@cancelB.all").should("have.length", 0)
    cy.get(paymentContent).should("be.visible")
    cy.get("@pollA.all").should("have.length", 1)
    cy.then(() => expect(errors).to.deep.equal([]))
  })

  it('A 404 that arrives while the modal is still opening should not leave the QR code on screen', () => {
    stubExpressCheckout(["pairing-a"])
    cy.intercept("GET", "**/payment/monitoring/pairing-a", notFound).as("poll")
    cy.intercept("POST", "**/payment/cancel/pairing-a", notFound)

    // The modal element exists as soon as the first poll is sent, but is not shown yet
    cy.get(homePage.twintExpressBtn).first().click()
    cy.wait("@poll")

    cy.get(modal, { timeout: 5000 }).should("not.exist")
    cy.get("@poll.all").should("have.length", 1)
    cy.then(() => expect(errors).to.deep.equal([]))
  })
})
