import React from 'react';
import { Link } from 'react-router-dom';
import Logo from './Logo';
import { businessCovers, coverTypes } from '../data/covers';
import { SITE, REGULATORY_LINE } from '../config/site';
import { openConsent } from '../lib/consent';
import './Footer.css';

const Footer = () => (
  <footer className="footer">
    <div className="container">
      <div className="footer-content">
        <div className="footer-brand">
          <Link to="/" className="footer-logo" aria-label="Polished Insurance home"><Logo height={56} className="logo-footer" variant="footer" /></Link>
          <p>Specialist insurance for UK cleaning businesses, arranged by a team that understands your trade.</p>
          <p className="footer-contact-line">
            <a href={SITE.phoneHref}>{SITE.phoneDisplay}</a><br />
            <a href={`mailto:${SITE.email}`}>{SITE.email}</a><br />
            <span>{SITE.hours}</span>
          </p>
        </div>

        <div className="footer-links">
          <p className="footer-heading">Cleaning businesses</p>
          <ul>
            {businessCovers.map((c) => (
              <li key={c.slug}><Link to={`/cleaning-insurance/${c.slug}`}>{c.title}</Link></li>
            ))}
          </ul>
        </div>

        <div className="footer-links">
          <p className="footer-heading">Covers</p>
          <ul>
            {coverTypes.map((c) => (
              <li key={c.slug}><Link to={`/cleaning-insurance/${c.slug}`}>{c.title.replace(/ (for|&) Clean.*$/, '')}</Link></li>
            ))}
          </ul>
          <p className="footer-heading footer-heading-gap">Help</p>
          <ul>
            <li><Link to="/get-a-quote">Get a quote</Link></li>
            <li><Link to="/guides">Insurance guides</Link></li>
            <li><Link to="/about-us">About us</Link></li>
          </ul>
        </div>

        <div className="footer-links">
          <p className="footer-heading">Legal</p>
          <ul>
            <li><Link to="/privacy-policy">Privacy policy</Link></li>
            <li><Link to="/terms-of-business">Terms of business</Link></li>
            <li><Link to="/complaints">Complaints</Link></li>
            <li><Link to="/cookie-policy">Cookie policy</Link></li>
            <li><button type="button" className="footer-link-button" onClick={openConsent}>Cookie settings</button></li>
          </ul>
        </div>
      </div>

      <div className="footer-bottom">
        <p className="footer-disclaimer">{REGULATORY_LINE}</p>
        <p className="footer-disclaimer">
          The information on this website is general guidance about insurance for cleaning businesses and is not personal advice.
          Cover is subject to the terms, conditions and exclusions of the policy, and to insurer acceptance.
        </p>
        <p>&copy; {new Date().getFullYear()} {SITE.name}. All rights reserved.</p>
        <p className="footer-credit">
          Website created by{' '}
          <a href="https://www.integrate-tech.co.uk" target="_blank" rel="noopener noreferrer">Integrate Tech</a>
        </p>
      </div>
    </div>
  </footer>
);

export default Footer;
